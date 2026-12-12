<?php
declare(strict_types=1);

namespace TeampassWebSocket;

use Ratchet\MessageComponentInterface;
use Ratchet\ConnectionInterface;
use Exception;

/**
 * Main WebSocket server implementation
 *
 * Handles WebSocket lifecycle events (open, message, close, error)
 * and coordinates between authentication, connection management,
 * and message handling components.
 */
class WebSocketServer implements MessageComponentInterface
{
    private ConnectionManager $connections;
    private AuthValidator $authValidator;
    private MessageHandler $messageHandler;
    private RateLimiter $rateLimiter;
    private Logger $logger;
    private array $config;

    /** @var array<string, list<int>> Failed auth timestamps indexed by IP */
    private array $failedAuthByIp = [];
    private int $lastFailedAuthCleanup = 0;

    /** Maximum failed auth attempts per IP within the window before blocking */
    private const MAX_FAILED_AUTH = 10;

    /** Sliding window for failed auth rate limiting (seconds) */
    private const FAILED_AUTH_WINDOW_SEC = 60;

    public function __construct(
        ConnectionManager $connections,
        AuthValidator $authValidator,
        MessageHandler $messageHandler,
        RateLimiter $rateLimiter,
        Logger $logger,
        array $config
    ) {
        $this->connections = $connections;
        $this->authValidator = $authValidator;
        $this->messageHandler = $messageHandler;
        $this->rateLimiter = $rateLimiter;
        $this->logger = $logger;
        $this->config = $config;
    }

    /**
     * Called when a new WebSocket connection is opened
     *
     * @param ConnectionInterface $conn The new connection
     */
    public function onOpen(ConnectionInterface $conn): void
    {
        $this->logger->debug('New connection attempt', [
            'resourceId' => $conn->resourceId,
        ]);

        // Extract query parameters from WebSocket handshake
        $queryString = $conn->httpRequest->getUri()->getQuery();
        parse_str($queryString, $params);
        $token = isset($params['token']) && is_string($params['token']) ? $params['token'] : '';

        // Reject IPs that have exceeded the failed-auth rate limit
        $remoteIp = $conn->remoteAddress ?? '';
        if ($this->isAuthRateLimited($remoteIp)) {
            $this->logger->warning('Auth rate limit exceeded by IP', [
                'resourceId' => $conn->resourceId,
                'ip' => filter_var($remoteIp, FILTER_VALIDATE_IP) ?: null,
            ]);
            $conn->closeCause = 'rate_limited';
            $conn->send(json_encode([
                'type' => 'error',
                'error_code' => 'rate_limited',
                'message' => 'Too many failed authentication attempts.',
            ]));
            $conn->close();
            return;
        }

        // Extract cookies from HTTP headers
        $cookies = $this->extractCookies($conn);

        try {
            $userData = $token === '' ? null : $this->authValidator->validateFromToken($token);
            if ($userData === null && $token !== '') {
                $userData = $this->authValidator->validateFromJwt($token);
            }
            if ($userData === null && !empty($cookies['PHPSESSID'])) {
                $userData = $this->authValidator->validateFromSession($cookies['PHPSESSID']);
            }
        } catch (\Throwable $exception) {
            $this->logger->exception('WebSocket authentication unavailable', $exception, ['resourceId' => $conn->resourceId]);
            $conn->closeCause = 'auth_unavailable';
            $this->sendAuthorizationUnavailable($conn);
            $conn->close();
            return;
        }

        // Reject unauthenticated connections
        if ($userData === null) {
            $conn->closeCause = 'auth_failed';
            $this->logger->warning('Authentication failed', [
                'resourceId' => $conn->resourceId,
                'has_token' => !empty($params['token']),
                'has_session' => !empty($cookies['PHPSESSID']),
            ]);

            // Record the failure for rate limiting before closing
            $this->recordFailedAuth($remoteIp);

            $conn->send(json_encode([
                'type' => 'error',
                'error_code' => 'auth_failed',
                'message' => 'Authentication required. Provide a valid session or JWT token.',
            ]));

            $conn->close();
            return;
        }

        // Check connection limit per user
        $existingConnections = $this->connections->getUserConnections($userData['user_id']);
        $maxConnections = $this->config['max_connections_per_user'] ?? 5;

        if (count($existingConnections) >= $maxConnections) {
            $conn->closeCause = 'max_connections';
            $this->logger->warning('Connection limit exceeded', [
                'resourceId' => $conn->resourceId,
                'user_id' => $userData['user_id'],
                'current_connections' => count($existingConnections),
                'max_connections' => $maxConnections,
            ]);

            $conn->send(json_encode([
                'type' => 'error',
                'error_code' => 'max_connections',
                'message' => "Maximum {$maxConnections} simultaneous connections per user.",
            ]));

            $conn->close();
            return;
        }

        // Store user data on connection object
        $conn->userData = $userData;
        $conn->connectedAt = time();
        $conn->lastPong = time();
        $conn->subscriptions = [];

        // Register the connection
        $this->connections->addConnection($userData['user_id'], $conn);

        $this->logger->info('Connection established', [
            'resourceId' => $conn->resourceId,
            'user_id' => $userData['user_id'],
            'user_login' => $userData['user_login'],
            'auth_method' => $userData['auth_method'],
            'total_connections' => $this->connections->getConnectionCount(),
        ]);

        // Send a credential for reconnecting without reloading the page.
        $connectedMsg = [
            'type' => 'connected',
            'user_id' => $userData['user_id'],
            'user_login' => $userData['user_login'],
            'user_display_name' => $userData['user_display_name'] ?? $userData['user_login'],
            'server_time' => time(),
            'config' => [
                'ping_interval' => $this->config['ping_interval_sec'] ?? 30,
            ],
        ];
        if (!empty($userData['reconnect_token'])) {
            $connectedMsg['reconnect_token'] = $userData['reconnect_token'];
        }
        $conn->send(json_encode($connectedMsg));
    }

    /**
     * Called when a message is received from a client
     *
     * @param ConnectionInterface $conn The connection that sent the message
     * @param string $msg The message content
     */
    public function onMessage(ConnectionInterface $conn, $msg): void
    {
        if (!$this->connections->getAllConnections()->contains($conn)) {
            return;
        }
        // Check message size
        $maxSize = $this->config['max_message_size'] ?? 65536;
        if (strlen($msg) > $maxSize) {
            $this->logger->warning('Message too large', [
                'resourceId' => $conn->resourceId,
                'size' => strlen($msg),
                'max_size' => $maxSize,
            ]);

            $conn->send(json_encode([
                'type' => 'error',
                'error_code' => 'message_too_large',
                'message' => "Message exceeds maximum size of {$maxSize} bytes.",
            ]));

            return;
        }

        // Parse JSON message
        $message = json_decode($msg, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->warning('Invalid JSON received', [
                'resourceId' => $conn->resourceId,
                'error' => json_last_error_msg(),
            ]);

            $conn->send(json_encode([
                'type' => 'error',
                'error_code' => 'invalid_json',
                'message' => 'Message must be valid JSON.',
            ]));

            return;
        }

        if (!is_array($message)) {
            $conn->send(json_encode([
                'type' => 'error', 'error_code' => 'invalid_request', 'message' => 'An action object is required.',
            ]));
            return;
        }
        if (!in_array($message['action'] ?? null, ['ping', 'pong'], true)) {
            $authorized = $this->recheckConnection($conn);
            if ($authorized === null) {
                $this->sendAuthorizationUnavailable($conn, $message);
            }
            if ($authorized !== true) {
                return;
            }
        }

        try {
            $response = $this->messageHandler->handle($conn, $message);
            if ($response !== null) {
                $conn->send(json_encode($response, JSON_THROW_ON_ERROR));
            }
        } catch (\MeekroDBException | \mysqli_sql_exception $exception) {
            $this->logger->exception('WebSocket database request failed', $exception, ['resourceId' => $conn->resourceId]);
            $this->sendAuthorizationUnavailable($conn, $message);
        } catch (\Throwable $exception) {
            $this->logger->exception('WebSocket message processing failed', $exception, ['resourceId' => $conn->resourceId]);
            $conn->closeCause = 'message_processing_error';
            $conn->close();
        }
    }

    /** Recheck a socket, returning null when authorization cannot currently be verified. */
    public function recheckConnection(ConnectionInterface $conn): ?bool
    {
        try {
            $httpUser = null;
            if ($this->authValidator->isConnectionAuthorized($conn->userData ?? [], $httpUser)) {
                if ($httpUser !== null && ($conn->userData['auth_method'] ?? null) === 'ws_token' &&
                    (int) $httpUser['session_end'] > (int) $conn->userData['reconnect_session_end']) {
                    $newToken = \issueWebSocketSessionToken($httpUser, (int) $httpUser['session_end'] - time());
                    if ($newToken !== null) {
                        $conn->send(json_encode(['type' => 'connected', 'reconnect_token' => $newToken], JSON_THROW_ON_ERROR));
                        $conn->userData['reconnect_session_end'] = (int) $httpUser['session_end'];
                    }
                }
                return true;
            }
        } catch (\Throwable $exception) {
            $this->logger->exception('WebSocket session check unavailable', $exception, ['resourceId' => $conn->resourceId]);
            return null;
        }
        $conn->closeCause = 'session_invalid';
        $conn->send(json_encode([
            'type' => 'error', 'error_code' => 'auth_failed', 'message' => 'The session is no longer active.',
        ]));
        $conn->close();
        return false;
    }

    private function sendAuthorizationUnavailable(ConnectionInterface $conn, array $request = []): void
    {
        $response = [
            'type' => 'error',
            'error_code' => 'auth_unavailable',
            'message' => 'Authorization is temporarily unavailable. Try again.',
        ];
        if (is_string($request['request_id'] ?? null) && strlen($request['request_id']) <= 128) {
            $response['request_id'] = $request['request_id'];
        }
        $conn->send(json_encode($response, JSON_THROW_ON_ERROR));
    }

    /**
     * Called when a connection is closed
     *
     * @param ConnectionInterface $conn The connection that closed
     */
    public function onClose(ConnectionInterface $conn): void
    {
        $userId = $conn->userData['user_id'] ?? null;
        $userLogin = $conn->userData['user_login'] ?? 'unknown';
        $userDisplayName = $conn->userData['user_display_name'] ?? $userLogin;
        $connectedAt = $conn->connectedAt ?? null;
        $duration = $connectedAt ? time() - $connectedAt : 0;

        // Release edition locks if this user has no other active connections
        if ($userId !== null) {
            $remainingUserConns = $this->connections->getUserConnections((int) $userId);
            // Exclude the current closing connection from the count
            $otherConns = array_filter(
                $remainingUserConns,
                fn($c) => $c->resourceId !== $conn->resourceId
            );

            if (empty($otherConns)) {
                $this->releaseEditionLocks((int) $userId, $userLogin, $userDisplayName);
                $this->releaseKbEditionLocks((int) $userId, $userLogin, $userDisplayName);
            }
        }

        // Clear volatile consultation presence held by this browser tab.
        $affectedViews = $this->connections->clearItemViewsForConnection($conn);
        $affectedKbViews = $this->connections->clearKbViewsForConnection($conn);
        $this->connections->removeConnection($conn);
        $this->rateLimiter->cleanup($conn);
        try {
            foreach ($affectedViews as $target) {
                $this->connections->broadcastItemViewersChanged($target['folder_id'], $target['item_id']);
            }
            foreach ($affectedKbViews as $target) {
                $this->connections->broadcastKbViewersChanged($target['kb_id']);
            }
        } catch (\Throwable $exception) {
            $this->logger->exception('Could not send updated consultation presence', $exception);
        }

        $this->logger->info('Connection closed', [
            'resourceId' => $conn->resourceId,
            'user_id' => $userId ?? 'unknown',
            'user_login' => $userLogin,
            'duration_seconds' => $duration,
            'cause' => $conn->closeCause ?? 'transport_closed',
            'remaining_connections' => $this->connections->getConnectionCount(),
        ]);
    }

    /**
     * Release all edition locks held by a disconnected user
     * and emit WebSocket events to notify other users.
     *
     * @param int $userId The user ID whose locks should be released
     * @param string $userLogin The user login for notification payload
     * @param string $userDisplayName The friendly user display name for notification payload
     */
    private function releaseEditionLocks(int $userId, string $userLogin, string $userDisplayName): void
    {
        $tablePrefix = defined('DB_PREFIX') ? DB_PREFIX : 'teampass_';

        try {
            // Find all edition locks held by this user, with folder info
            $locks = \DB::query(
                'SELECT ie.item_id, i.id_tree AS folder_id
                 FROM %l ie
                 JOIN %l i ON ie.item_id = i.id
                 WHERE ie.user_id = %i',
                $tablePrefix . 'items_edition',
                $tablePrefix . 'items',
                $userId
            );

            if (empty($locks)) {
                return;
            }

            // Delete all edition locks for this user
            \DB::delete(
                $tablePrefix . 'items_edition',
                'user_id = %i',
                $userId
            );

            // Check if WebSocket events table is available
            $wsEnabled = \DB::queryFirstField(
                'SELECT valeur FROM %l WHERE intitule = %s',
                $tablePrefix . 'misc',
                'websocket_enabled'
            );

            if ($wsEnabled !== '1') {
                return;
            }

            // Emit item_edition_stopped event for each released lock
            foreach ($locks as $lock) {
                \DB::insert(
                    $tablePrefix . 'websocket_events',
                    [
                        'event_type' => 'item_edition_stopped',
                        'target_type' => 'folder',
                        'target_id' => (int) $lock['folder_id'],
                        'payload' => json_encode([
                            'item_id' => (int) $lock['item_id'],
                            'folder_id' => (int) $lock['folder_id'],
                            'user_login' => $userLogin,
                            'user_display_name' => $userDisplayName,
                            'user_id' => $userId,
                            'reason' => 'disconnected',
                            'server_timestamp' => time(),
                        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ]
                );
            }

            $this->logger->info('Released edition locks on disconnect', [
                'user_id' => $userId,
                'user_login' => $userLogin,
                'locks_released' => count($locks),
            ]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to release edition locks on disconnect', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Release all KB edition locks held by a disconnected user
     * and emit WebSocket events to notify other users.
     *
     * @param int $userId The user ID whose locks should be released
     * @param string $userLogin The user login for notification payload
     * @param string $userDisplayName The friendly user display name for notification payload
     */
    private function releaseKbEditionLocks(int $userId, string $userLogin, string $userDisplayName): void
    {
        $tablePrefix = defined('DB_PREFIX') ? DB_PREFIX : 'teampass_';

        try {
            $locks = \DB::query(
                'SELECT kb_id
                 FROM %l
                 WHERE user_id = %i',
                $tablePrefix . 'kb_edition',
                $userId
            );

            if (empty($locks)) {
                return;
            }

            \DB::delete(
                $tablePrefix . 'kb_edition',
                'user_id = %i',
                $userId
            );

            $wsEnabled = \DB::queryFirstField(
                'SELECT valeur FROM %l WHERE intitule = %s',
                $tablePrefix . 'misc',
                'websocket_enabled'
            );

            if ($wsEnabled !== '1') {
                return;
            }

            foreach ($locks as $lock) {
                \DB::insert(
                    $tablePrefix . 'websocket_events',
                    [
                        'event_type' => 'kb_edition_stopped',
                        'target_type' => 'kb',
                        'target_id' => null,
                        'payload' => json_encode([
                            'kb_id' => (int) $lock['kb_id'],
                            'user_login' => $userLogin,
                            'user_display_name' => $userDisplayName,
                            'user_id' => $userId,
                            'reason' => 'disconnected',
                            'server_timestamp' => time(),
                        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ]
                );
            }

            $this->logger->info('Released KB edition locks on disconnect', [
                'user_id' => $userId,
                'user_login' => $userLogin,
                'locks_released' => count($locks),
            ]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to release KB edition locks on disconnect', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Called when an error occurs on a connection
     *
     * @param ConnectionInterface $conn The connection with the error
     * @param Exception $e The exception that occurred
     */
    public function onError(ConnectionInterface $conn, Exception $e): void
    {
        $this->logger->exception('Connection error', $e, [
            'resourceId' => $conn->resourceId,
            'user_id' => $conn->userData['user_id'] ?? null,
        ]);

        $conn->closeCause = 'connection_error';
        $conn->close();
    }

    /**
     * Extract cookies from HTTP request headers
     *
     * @param ConnectionInterface $conn The connection with HTTP request
     * @return array Associative array of cookie name => value
     */
    private function extractCookies(ConnectionInterface $conn): array
    {
        $cookies = [];

        $cookieHeader = $conn->httpRequest->getHeader('Cookie');
        if (!empty($cookieHeader)) {
            $cookieString = is_array($cookieHeader) ? $cookieHeader[0] : $cookieHeader;

            foreach (explode(';', $cookieString) as $cookie) {
                $parts = explode('=', trim($cookie), 2);
                if (count($parts) === 2) {
                    $cookies[trim($parts[0])] = trim($parts[1]);
                }
            }
        }

        return $cookies;
    }

    /**
     * Check whether an IP address has exceeded the failed-auth rate limit.
     */
    private function isAuthRateLimited(string $ip): bool
    {
        // Connections from localhost are always from the reverse proxy —
        // rate limiting by IP would block all users at once.
        if ($this->isProxyLoopback($ip)) {
            return false;
        }

        $now = time();
        $windowStart = $now - self::FAILED_AUTH_WINDOW_SEC;
        if ($this->lastFailedAuthCleanup <= $windowStart) {
            foreach ($this->failedAuthByIp as $address => $failures) {
                if (end($failures) <= $windowStart) {
                    unset($this->failedAuthByIp[$address]);
                }
            }
            $this->lastFailedAuthCleanup = $now;
        }

        if (!isset($this->failedAuthByIp[$ip])) {
            return false;
        }

        // Keep only timestamps within the current window
        $this->failedAuthByIp[$ip] = array_values(
            array_filter($this->failedAuthByIp[$ip], fn(int $ts): bool => $ts > $windowStart)
        );

        return count($this->failedAuthByIp[$ip]) >= self::MAX_FAILED_AUTH;
    }

    /**
     * Record a failed authentication attempt for an IP address.
     */
    private function recordFailedAuth(string $ip): void
    {
        if ($this->isProxyLoopback($ip)) {
            return;
        }

        $this->failedAuthByIp[$ip][] = time();
    }

    private function isProxyLoopback(string $ip): bool
    {
        return $ip === '' || $ip === '127.0.0.1' || $ip === '::1' || $ip === '::ffff:127.0.0.1';
    }

    /**
     * Get the connection manager instance
     *
     * @return ConnectionManager
     */
    public function getConnectionManager(): ConnectionManager
    {
        return $this->connections;
    }

    /**
     * Get server statistics
     *
     * @return array
     */
    public function getStats(): array
    {
        return $this->connections->getStats();
    }
}
