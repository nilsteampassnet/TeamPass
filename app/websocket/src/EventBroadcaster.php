<?php
declare(strict_types=1);

namespace TeampassWebSocket;

use React\EventLoop\LoopInterface;
use Exception;

/**
 * Broadcasts events from database to WebSocket clients
 *
 * Polls the websocket_events table for new events and dispatches them
 * to the appropriate clients based on target type (user, folder, broadcast).
 */
class EventBroadcaster
{
    private const RETRY_DELAY_SECONDS = 5;

    private ConnectionManager $connections;
    private Logger $logger;
    private LoopInterface $loop;
    private array $config;

    /**
     * Database table prefix
     */
    private string $tablePrefix;

    /**
     * Flag to track if broadcaster is running
     */
    private bool $isRunning = false;

    public function __construct(
        ConnectionManager $connections,
        Logger $logger,
        LoopInterface $loop,
        array $config
    ) {
        $this->connections = $connections;
        $this->logger = $logger;
        $this->loop = $loop;
        $this->config = $config;
        $this->tablePrefix = defined('DB_PREFIX') ? DB_PREFIX : 'teampass_';
    }

    /**
     * Start the event broadcaster
     *
     * Sets up periodic timers for polling events and cleanup.
     */
    public function start(): void
    {
        if ($this->isRunning) {
            $this->logger->warning('EventBroadcaster already running');
            return;
        }

        $this->isRunning = true;

        // Poll interval in seconds (config is in milliseconds)
        $pollInterval = ($this->config['poll_interval_ms'] ?? 200) / 1000;

        // Add periodic timer for polling events
        $this->loop->addPeriodicTimer($pollInterval, function () {
            $this->pollAndBroadcast();
        });

        // Add periodic timer for cleanup (default: every hour)
        $cleanupInterval = $this->config['cleanup_interval_sec'] ?? 3600;
        $this->loop->addPeriodicTimer($cleanupInterval, function () {
            $this->cleanupOldEvents();
        });

        $this->logger->info('EventBroadcaster started', [
            'poll_interval_ms' => $this->config['poll_interval_ms'] ?? 200,
            'cleanup_interval_sec' => $cleanupInterval,
        ]);
    }

    /**
     * Poll database for new events and broadcast them
     */
    public function pollAndBroadcast(): void
    {
        $batchSize = $this->config['poll_batch_size'] ?? 100;
        $tableName = $this->tablePrefix . 'websocket_events';

        // Serialize pollers without holding any queue row or gap lock while
        // reading permissions and sending. A crash leaves unsent rows pending.
        $pollLock = 'tp-ws-events-' . substr(hash('sha256', \DB::getMDB()->dbName . ':' . $tableName), 0, 48);
        try {
            if ((int) \DB::queryFirstField('SELECT GET_LOCK(%s, 0)', $pollLock) !== 1) {
                return;
            }
            $lockLost = false;
            try {
                $events = \DB::query(
                    'SELECT * FROM %l
                     WHERE processed = 0 AND (processed_at IS NULL OR processed_at <= NOW())
                     ORDER BY created_at ASC, id ASC LIMIT %i',
                    $tableName,
                    $batchSize
                );
                if ($events === []) {
                    return;
                }

                $itemIds = [];
                $payloads = [];
                $processedIds = [];
                foreach ($events as $event) {
                    $payload = json_decode($event['payload'], true);
                    if (!is_array($payload)) {
                        $this->logger->warning('Invalid event payload JSON', ['event_id' => $event['id']]);
                        $processedIds[] = (int) $event['id'];
                        continue;
                    }
                    $payloads[(int) $event['id']] = $payload;
                    $itemId = ConnectionManager::eventItemId(['event' => $event['event_type'], 'data' => $payload]);
                    if ($itemId > 0) {
                        $itemIds[] = $itemId;
                    }
                }

                $this->connections->beginDeliveryBatch($itemIds);
                $deferredIds = [];
                $invalidatedFavorites = [];
                foreach ($events as $event) {
                    $id = (int) $event['id'];
                    if (!isset($payloads[$id])) {
                        continue;
                    }
                    try {
                        // All changes in this batch are already committed. One reload per account
                        // covers the batch, without repeating session checks for every bookmark.
                        if ($event['event_type'] === 'user_favorites_changed' && $event['target_type'] === 'user') {
                            $userId = (int) $event['target_id'];
                            if (!isset($invalidatedFavorites[$userId])) {
                                $this->dispatchEvent($event, $payloads[$id]);
                                $invalidatedFavorites[$userId] = true;
                            }
                        } else {
                            $this->dispatchEvent($event, $payloads[$id]);
                        }
                        $processedIds[] = $id;
                    } catch (\Throwable $exception) {
                        if (Logger::isDatabaseConnectionError($exception)) {
                            throw $exception;
                        }
                        $deferredIds[] = $id;
                        $this->logger->exception('WebSocket event deferred', $exception, ['event_id' => $id]);
                    }
                }
                if ($processedIds !== []) {
                    \DB::query(
                        'UPDATE %l SET processed = 1, processed_at = NOW() WHERE id IN %li',
                        $tableName,
                        $processedIds
                    );
                    $this->logger->debug('Events processed', ['count' => count($processedIds)]);
                }
                if ($deferredIds !== []) {
                    // Pending events use processed_at as the earliest next attempt.
                    \DB::query(
                        'UPDATE %l SET processed_at = DATE_ADD(NOW(), INTERVAL %i SECOND) WHERE id IN %li',
                        $tableName,
                        self::RETRY_DELAY_SECONDS,
                        $deferredIds
                    );
                }
            } catch (\Throwable $exception) {
                $lockLost = Logger::isDatabaseConnectionError($exception);
                throw $exception;
            } finally {
                $this->connections->endDeliveryBatch();
                if (!$lockLost) {
                    \DB::queryFirstField('SELECT RELEASE_LOCK(%s)', $pollLock);
                }
            }
        } catch (\Throwable $exception) {
            $this->logger->exception('WebSocket event poll failed', $exception);
        }
    }

    /**
     * Dispatch a single event to appropriate clients
     *
     * @param array $event Event data from database
     * @param array $payload Decoded event payload
     * @return bool True if the target type is supported
     */
    private function dispatchEvent(array $event, array $payload): bool
    {
        if ($event['event_type'] === 'user_favorites_changed') {
            if ($event['target_type'] !== 'user' || (int) $event['target_id'] <= 0) {
                return false;
            }
            // Invalidation only. No account, object or operation details cross the socket.
            $payload = [];
        }
        $message = [
            'type' => 'event',
            'event' => $event['event_type'],
            'data' => $payload,
            'timestamp' => strtotime($event['created_at']),
        ];

        $count = 0;

        switch ($event['target_type']) {
            case 'user':
                if (!empty($event['target_id'])) {
                    if ($event['event_type'] === 'folder_permission_changed') {
                        $this->connections->refreshUserFolderAccess((int) $event['target_id']);
                    }
                    $count = $this->connections->broadcastToUser((int) $event['target_id'], $message);
                }
                break;

            case 'folder':
                if (!empty($event['target_id'])) {
                    // Optionally exclude the user who triggered the event
                    $excludeUserId = $payload['exclude_user_id'] ?? null;
                    $count = $this->connections->broadcastToFolder(
                        (int) $event['target_id'],
                        $message,
                        $excludeUserId ? (int) $excludeUserId : null
                    );
                }
                break;

            case 'kb':
                $excludeUserId = $payload['exclude_user_id'] ?? null;
                $count = $this->connections->broadcastToKb(
                    $message,
                    $excludeUserId ? (int) $excludeUserId : null
                );
                break;

            case 'broadcast':
                $excludeUserId = $payload['exclude_user_id'] ?? null;
                $count = $this->connections->broadcastToAll(
                    $message,
                    $excludeUserId ? (int) $excludeUserId : null
                );
                break;

            default:
                $this->logger->warning('Unknown target type', [
                    'event_id' => $event['id'],
                    'target_type' => $event['target_type'],
                ]);
                return false;
        }

        if ($count > 0) {
            $this->logger->debug('Event dispatched', [
                'event_id' => $event['id'],
                'event_type' => $event['event_type'],
                'target_type' => $event['target_type'],
                'target_id' => $event['target_id'],
                'recipients' => $count,
            ]);
        }

        return true;
    }

    /**
     * Clean up old processed events from database
     */
    private function cleanupOldEvents(): void
    {
        try {
            $retentionHours = $this->config['event_retention_hours'] ?? 24;
            $eventsTable = $this->tablePrefix . 'websocket_events';
            $tokensTable = $this->tablePrefix . 'websocket_tokens';

            // Remove processed events older than the retention window
            \DB::query(
                'DELETE FROM %l WHERE processed = 1 AND processed_at < DATE_SUB(NOW(), INTERVAL %i HOUR)',
                $eventsTable,
                $retentionHours
            );
            $deletedEvents = \DB::affectedRows();

            // Remove expired WebSocket credentials.
            \DB::query('DELETE FROM %l WHERE expires_at < NOW()', $tokensTable);
            $deletedTokens = \DB::affectedRows();

            if ($deletedEvents > 0 || $deletedTokens > 0) {
                $this->logger->info('Periodic cleanup completed', [
                    'deleted_events' => $deletedEvents,
                    'deleted_tokens' => $deletedTokens,
                ]);
            }

        } catch (Exception $e) {
            $this->logger->exception('WebSocket cleanup failed', $e);
        }
    }

    /**
     * Manually trigger an event broadcast (for testing)
     *
     * @param string $eventType Event type name
     * @param string $targetType Target type (user, folder, broadcast)
     * @param int|null $targetId Target ID
     * @param array $payload Event payload data
     * @return bool True if dispatched successfully
     */
    public function triggerEvent(
        string $eventType,
        string $targetType,
        ?int $targetId,
        array $payload
    ): bool {
        $event = [
            'id' => 0,
            'event_type' => $eventType,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'created_at' => date('Y-m-d H:i:s'),
        ];

        return $this->dispatchEvent($event, $payload);
    }

    /**
     * Check if broadcaster is running
     */
    public function isRunning(): bool
    {
        return $this->isRunning;
    }
}
