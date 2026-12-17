<?php
declare(strict_types=1);

namespace TeampassWebSocket;

use SplObjectStorage;

/**
 * Manages WebSocket connections and subscriptions
 *
 * Handles tracking of all active connections, user-to-connection mapping,
 * and folder subscriptions for targeted message broadcasting.
 */
class ConnectionManager
{
    /**
     * All active connections
     */
    private SplObjectStorage $connections;

    /**
     * Connections indexed by user ID: [userId => [resourceId => conn, ...]]
     */
    private array $userConnections = [];

    /**
     * Connections subscribed to folders: [folderId => [resourceId => conn, ...]]
     */
    private array $folderSubscriptions = [];

    /**
     * Connections subscribed to the knowledge base channel: [resourceId => conn, ...]
     */
    private array $kbSubscriptions = [];

    /**
     * Item consultation presence by connection resource ID.
     *
     * @var array<int, array{folder_id: int, item_id: int, user_id: int, user_login: string, user_display_name: string}>
     */
    private array $itemViews = [];

    /**
     * Knowledge base consultation presence by connection resource ID.
     *
     * @var array<int, array{kb_id: int, user_id: int, user_login: string, user_display_name: string}>
     */
    private array $kbViews = [];

    private ?array $deliverySessions = null;
    private array $deliveryFolderIds = [];
    private array $deliveryItemIds = [];
    private array $deliveryItemsByUser = [];
    private array $deliveryKbAccess = [];

    public function __construct(private ?AuthValidator $authValidator = null)
    {
        $this->connections = new SplObjectStorage();
    }

    /** Bound redundant permission reads to one database event batch. */
    public function beginDeliveryBatch(array $itemIds): void
    {
        $this->deliverySessions = [];
        $this->deliveryItemIds = array_fill_keys($itemIds, true);
    }

    /** Discard event-batch authorization snapshots. */
    public function endDeliveryBatch(): void
    {
        $this->deliverySessions = null;
        $this->deliveryFolderIds = [];
        $this->deliveryItemIds = [];
        $this->deliveryItemsByUser = [];
        $this->deliveryKbAccess = [];
    }

    private function canDeliver(ConnectionInterface $conn): bool
    {
        if ($this->authValidator === null) {
            return true;
        }
        if ($this->deliverySessions === null) {
            return $this->authValidator->isConnectionAuthorized($conn->userData ?? []);
        }
        return $this->deliverySessions[$conn->resourceId] ??= $this->authValidator->isConnectionAuthorized($conn->userData ?? []);
    }

    private function canDeliverToFolder(ConnectionInterface $conn, int $folderId, array $message): bool
    {
        if (!$this->canDeliver($conn)) {
            return false;
        }
        if ($this->authValidator === null) {
            return true;
        }
        $userData = $conn->userData ?? [];
        $userId = (int) $userData['user_id'];
        $scope = $this->folderScopeKey($userData);
        $folders = $this->deliverySessions === null
            ? $this->authValidator->accessibleFolderIds($userData)
            : ($this->deliveryFolderIds[$userId][$scope] ??= $this->authValidator->accessibleFolderIds($userData));
        if (!in_array($folderId, $folders, true)) {
            return false;
        }

        $event = (string) ($message['event'] ?? '');
        // Move events are queued for both endpoints and carry both folder IDs.
        $fields = $scope !== 'web' ? ['folder_id', 'from_folder_id', 'to_folder_id']
            : (str_starts_with($event, 'folder_') ? ['folder_id'] : []);
        foreach ($fields as $field) {
            $referenced = (int) ($message['data'][$field] ?? 0);
            if ($referenced > 0 && !in_array($referenced, $folders, true)) {
                return false;
            }
        }
        $itemId = self::eventItemId($message);
        if ($itemId === 0) {
            return true;
        }
        if (!isset($this->deliveryItemIds[$itemId])) {
            return $this->authValidator->accessibleItemIds($userData, [$itemId], $folders) !== [];
        }
        $accessible = $this->deliveryItemsByUser[$userId][$scope] ??= array_fill_keys(
            $this->authValidator->accessibleItemIds($userData, array_keys($this->deliveryItemIds), $folders),
            true
        );
        return isset($accessible[$itemId]);
    }

    /** Identify the item whose restrictions apply to the event payload. */
    public static function eventItemId(array $message): int
    {
        return ($message['event'] ?? '') === 'item_copied' && isset($message['data']['new_item_id'])
            ? (int) $message['data']['new_item_id']
            : (int) ($message['data']['item_id'] ?? 0);
    }

    private function folderScopeKey(array $userData): string
    {
        return ($userData['auth_method'] ?? null) === 'jwt'
            ? serialize([$userData['allowed_folders'] ?? null, $userData['folders_list'] ?? ''])
            : 'web';
    }

    /**
     * Register a new authenticated connection
     *
     * @param int $userId The authenticated user's ID
     * @param ConnectionInterface $conn The WebSocket connection
     */
    public function addConnection(int $userId, ConnectionInterface $conn): void
    {
        $this->connections->attach($conn);

        if (!isset($this->userConnections[$userId])) {
            $this->userConnections[$userId] = [];
        }

        $this->userConnections[$userId][$conn->resourceId] = $conn;
    }

    /**
     * Remove a connection and clean up all its subscriptions
     *
     * @param ConnectionInterface $conn The connection to remove
     */
    public function removeConnection(ConnectionInterface $conn): void
    {
        $this->connections->detach($conn);
        $this->clearItemViewsForConnection($conn);
        $this->clearKbViewsForConnection($conn);

        // Get user ID from connection metadata
        $userId = $conn->userData['user_id'] ?? null;

        // Remove from user connections
        if ($userId !== null && isset($this->userConnections[$userId])) {
            unset($this->userConnections[$userId][$conn->resourceId]);

            // Clean up empty user entry
            if (empty($this->userConnections[$userId])) {
                unset($this->userConnections[$userId]);
            }
        }

        // Remove from all folder subscriptions
        foreach ($this->folderSubscriptions as $folderId => &$subscribers) {
            unset($subscribers[$conn->resourceId]);

            // Clean up empty folder entry
            if (empty($subscribers)) {
                unset($this->folderSubscriptions[$folderId]);
            }
        }

        unset($this->kbSubscriptions[$conn->resourceId]);
    }

    /**
     * Subscribe a user's connections to a folder channel
     *
     * @param int $userId The user ID
     * @param int $folderId The folder ID to subscribe to
     * @param ConnectionInterface|null $specificConn Optional specific connection (otherwise all user connections)
     */
    public function subscribeToFolder(int $userId, int $folderId, ?ConnectionInterface $specificConn = null): void
    {
        if (!isset($this->folderSubscriptions[$folderId])) {
            $this->folderSubscriptions[$folderId] = [];
        }

        if ($specificConn !== null) {
            // Subscribe specific connection
            $this->folderSubscriptions[$folderId][$specificConn->resourceId] = $specificConn;
            $this->trackSubscription($specificConn, 'folder', $folderId);
        } elseif (isset($this->userConnections[$userId])) {
            // Subscribe all user connections
            foreach ($this->userConnections[$userId] as $resourceId => $conn) {
                $this->folderSubscriptions[$folderId][$resourceId] = $conn;
                $this->trackSubscription($conn, 'folder', $folderId);
            }
        }
    }

    /**
     * Unsubscribe a user from a folder channel
     *
     * @param int $userId The user ID
     * @param int $folderId The folder ID to unsubscribe from
     * @param ConnectionInterface|null $specificConn Optional specific connection
     */
    public function unsubscribeFromFolder(int $userId, int $folderId, ?ConnectionInterface $specificConn = null): void
    {
        if (!isset($this->folderSubscriptions[$folderId])) {
            return;
        }

        if ($specificConn !== null) {
            unset($this->folderSubscriptions[$folderId][$specificConn->resourceId]);
            $this->untrackSubscription($specificConn, 'folder', $folderId);
        } elseif (isset($this->userConnections[$userId])) {
            foreach ($this->userConnections[$userId] as $resourceId => $conn) {
                unset($this->folderSubscriptions[$folderId][$resourceId]);
                $this->untrackSubscription($conn, 'folder', $folderId);
            }
        }

        // Clean up empty folder entry
        if (empty($this->folderSubscriptions[$folderId])) {
            unset($this->folderSubscriptions[$folderId]);
        }
    }

    /**
     * Subscribe a user's connection(s) to the global knowledge base channel.
     */
    public function subscribeToKb(int $userId, ?ConnectionInterface $specificConn = null): void
    {
        if ($specificConn !== null) {
            $this->kbSubscriptions[$specificConn->resourceId] = $specificConn;
            $this->trackSubscription($specificConn, 'kb', 0);
            return;
        }

        foreach ($this->userConnections[$userId] ?? [] as $resourceId => $conn) {
            $this->kbSubscriptions[$resourceId] = $conn;
            $this->trackSubscription($conn, 'kb', 0);
        }
    }

    /**
     * Unsubscribe a user's connection(s) from the global knowledge base channel.
     */
    public function unsubscribeFromKb(int $userId, ?ConnectionInterface $specificConn = null): void
    {
        if ($specificConn !== null) {
            unset($this->kbSubscriptions[$specificConn->resourceId]);
            $this->untrackSubscription($specificConn, 'kb', 0);
            return;
        }

        foreach ($this->userConnections[$userId] ?? [] as $conn) {
            unset($this->kbSubscriptions[$conn->resourceId]);
            $this->untrackSubscription($conn, 'kb', 0);
        }
    }

    /**
     * Track subscription on connection object
     */
    private function trackSubscription(ConnectionInterface $conn, string $type, int $id): void
    {
        $subscriptions = $conn->subscriptions ?? [];

        $key = "{$type}:{$id}";
        if (!in_array($key, $subscriptions, true)) {
            $subscriptions[] = $key;
            $conn->subscriptions = $subscriptions;
        }
    }

    /**
     * Remove subscription tracking from connection object
     */
    private function untrackSubscription(ConnectionInterface $conn, string $type, int $id): void
    {
        if (!isset($conn->subscriptions)) {
            return;
        }

        $key = "{$type}:{$id}";
        $conn->subscriptions = array_values(array_filter(
            $conn->subscriptions,
            fn(string $sub): bool => $sub !== $key
        ));
    }

    /**
     * Get all connections for a specific user
     *
     * @param int $userId The user ID
     * @return ConnectionInterface[]
     */
    public function getUserConnections(int $userId): array
    {
        return $this->userConnections[$userId] ?? [];
    }

    /**
     * Get all connections subscribed to a folder
     *
     * @param int $folderId The folder ID
     * @return ConnectionInterface[]
     */
    public function getFolderSubscribers(int $folderId): array
    {
        return $this->folderSubscriptions[$folderId] ?? [];
    }

    /**
     * Get all connections subscribed to the knowledge base channel.
     *
     * @return ConnectionInterface[]
     */
    public function getKbSubscribers(): array
    {
        return $this->kbSubscriptions;
    }

    /**
     * Mark a connection as viewing an item in read-only mode.
     *
     * @return array<int, array{folder_id: int, item_id: int}> Presence targets whose viewer list changed
     */
    public function startItemView(ConnectionInterface $conn, int $folderId, int $itemId): array
    {
        $resourceId = (int) $conn->resourceId;
        $affected = [];
        $existing = $this->itemViews[$resourceId] ?? null;

        if ($existing !== null
            && (int) $existing['folder_id'] === $folderId
            && (int) $existing['item_id'] === $itemId
        ) {
            return [];
        }

        if ($existing !== null) {
            $affected[] = [
                'folder_id' => (int) $existing['folder_id'],
                'item_id' => (int) $existing['item_id'],
            ];
        }

        $this->itemViews[$resourceId] = [
            'folder_id' => $folderId,
            'item_id' => $itemId,
            'user_id' => (int) ($conn->userData['user_id'] ?? 0),
            'user_login' => (string) ($conn->userData['user_login'] ?? ''),
            'user_display_name' => (string) ($conn->userData['user_display_name'] ?? $conn->userData['user_login'] ?? ''),
        ];

        $affected[] = [
            'folder_id' => $folderId,
            'item_id' => $itemId,
        ];

        return $this->uniqueItemViewTargets($affected);
    }

    /**
     * Stop read-only item viewing for a connection.
     *
     * @return array<int, array{folder_id: int, item_id: int}> Presence targets whose viewer list changed
     */
    public function stopItemView(ConnectionInterface $conn, ?int $folderId = null, ?int $itemId = null): array
    {
        $resourceId = (int) $conn->resourceId;
        $existing = $this->itemViews[$resourceId] ?? null;

        if ($existing === null) {
            return [];
        }

        if ($folderId !== null && (int) $existing['folder_id'] !== $folderId) {
            return [];
        }

        if ($itemId !== null && (int) $existing['item_id'] !== $itemId) {
            return [];
        }

        unset($this->itemViews[$resourceId]);

        return [[
            'folder_id' => (int) $existing['folder_id'],
            'item_id' => (int) $existing['item_id'],
        ]];
    }

    /**
     * Clear all read-only item views for a connection.
     *
     * @return array<int, array{folder_id: int, item_id: int}> Presence targets whose viewer list changed
     */
    public function clearItemViewsForConnection(ConnectionInterface $conn): array
    {
        return $this->stopItemView($conn);
    }

    /**
     * Get unique users currently viewing an item.
     *
     * @return array<int, array{user_id: int, user_login: string, user_display_name: string}>
     */
    public function getItemViewers(int $folderId, int $itemId): array
    {
        $viewers = [];

        foreach ($this->itemViews as $view) {
            if ((int) $view['folder_id'] !== $folderId || (int) $view['item_id'] !== $itemId) {
                continue;
            }

            $userId = (int) $view['user_id'];
            if ($userId <= 0) {
                continue;
            }

            $viewers[$userId] = [
                'user_id' => $userId,
                'user_login' => (string) $view['user_login'],
                'user_display_name' => $view['user_display_name'],
            ];
        }

        return array_values($viewers);
    }

    /**
     * Get the item consultation presence state for a folder.
     *
     * @return array<int, array{item_id: int, viewers: array<int, array{user_id: int, user_login: string, user_display_name: string}>}>
     */
    public function getItemViewersForFolder(int $folderId): array
    {
        $items = [];

        foreach ($this->itemViews as $view) {
            if ((int) $view['folder_id'] !== $folderId) {
                continue;
            }

            $itemId = (int) $view['item_id'];
            $userId = (int) $view['user_id'];
            if ($itemId <= 0 || $userId <= 0) {
                continue;
            }

            if (!isset($items[$itemId])) {
                $items[$itemId] = [
                    'item_id' => $itemId,
                    'viewers' => [],
                ];
            }

            $items[$itemId]['viewers'][$userId] = [
                'user_id' => $userId,
                'user_login' => (string) $view['user_login'],
                'user_display_name' => $view['user_display_name'],
            ];
        }

        foreach ($items as &$item) {
            $item['viewers'] = array_values($item['viewers']);
        }
        unset($item);

        return array_values($items);
    }

    /**
     * Mark a connection as viewing a knowledge base article.
     *
     * @return array<int, array{kb_id: int}> Presence targets whose viewer list changed
     */
    public function startKbView(ConnectionInterface $conn, int $kbId): array
    {
        $resourceId = (int) $conn->resourceId;
        $affected = [];
        $existing = $this->kbViews[$resourceId] ?? null;

        if ($existing !== null && (int) $existing['kb_id'] === $kbId) {
            return [];
        }

        if ($existing !== null) {
            $affected[] = ['kb_id' => (int) $existing['kb_id']];
        }

        $this->kbViews[$resourceId] = [
            'kb_id' => $kbId,
            'user_id' => (int) ($conn->userData['user_id'] ?? 0),
            'user_login' => (string) ($conn->userData['user_login'] ?? ''),
            'user_display_name' => (string) ($conn->userData['user_display_name'] ?? $conn->userData['user_login'] ?? ''),
        ];

        $affected[] = ['kb_id' => $kbId];

        return $this->uniqueKbViewTargets($affected);
    }

    /**
     * Stop knowledge base viewing for a connection.
     *
     * @return array<int, array{kb_id: int}> Presence targets whose viewer list changed
     */
    public function stopKbView(ConnectionInterface $conn, ?int $kbId = null): array
    {
        $resourceId = (int) $conn->resourceId;
        $existing = $this->kbViews[$resourceId] ?? null;

        if ($existing === null) {
            return [];
        }

        if ($kbId !== null && (int) $existing['kb_id'] !== $kbId) {
            return [];
        }

        unset($this->kbViews[$resourceId]);

        return [['kb_id' => (int) $existing['kb_id']]];
    }

    /**
     * Clear all knowledge base views for a connection.
     *
     * @return array<int, array{kb_id: int}> Presence targets whose viewer list changed
     */
    public function clearKbViewsForConnection(ConnectionInterface $conn): array
    {
        return $this->stopKbView($conn);
    }

    /**
     * Get unique users currently viewing a knowledge base article.
     *
     * @return array<int, array{user_id: int, user_login: string, user_display_name: string}>
     */
    public function getKbViewers(int $kbId): array
    {
        $viewers = [];

        foreach ($this->kbViews as $view) {
            if ((int) $view['kb_id'] !== $kbId) {
                continue;
            }

            $userId = (int) $view['user_id'];
            if ($userId <= 0) {
                continue;
            }

            $viewers[$userId] = [
                'user_id' => $userId,
                'user_login' => (string) $view['user_login'],
                'user_display_name' => $view['user_display_name'],
            ];
        }

        return array_values($viewers);
    }

    /**
     * Get the knowledge base consultation presence state for the KB channel.
     *
     * @return array<int, array{kb_id: int, viewers: array<int, array{user_id: int, user_login: string, user_display_name: string}>}>
     */
    public function getKbViewersForKb(): array
    {
        $articles = [];

        foreach ($this->kbViews as $view) {
            $kbId = (int) $view['kb_id'];
            $userId = (int) $view['user_id'];
            if ($kbId <= 0 || $userId <= 0) {
                continue;
            }

            if (!isset($articles[$kbId])) {
                $articles[$kbId] = [
                    'kb_id' => $kbId,
                    'viewers' => [],
                ];
            }

            $articles[$kbId]['viewers'][$userId] = [
                'user_id' => $userId,
                'user_login' => (string) $view['user_login'],
                'user_display_name' => $view['user_display_name'],
            ];
        }

        foreach ($articles as &$article) {
            $article['viewers'] = array_values($article['viewers']);
        }
        unset($article);

        return array_values($articles);
    }

    /**
     * @param array<int, array{folder_id: int, item_id: int}> $targets
     * @return array<int, array{folder_id: int, item_id: int}>
     */
    private function uniqueItemViewTargets(array $targets): array
    {
        $unique = [];

        foreach ($targets as $target) {
            $key = (int) $target['folder_id'] . ':' . (int) $target['item_id'];
            $unique[$key] = [
                'folder_id' => (int) $target['folder_id'],
                'item_id' => (int) $target['item_id'],
            ];
        }

        return array_values($unique);
    }

    /**
     * @param array<int, array{kb_id: int}> $targets
     * @return array<int, array{kb_id: int}>
     */
    private function uniqueKbViewTargets(array $targets): array
    {
        $unique = [];

        foreach ($targets as $target) {
            $kbId = (int) $target['kb_id'];
            $unique[$kbId] = ['kb_id' => $kbId];
        }

        return array_values($unique);
    }

    /**
     * Get all active connections
     *
     * @return SplObjectStorage
     */
    public function getAllConnections(): SplObjectStorage
    {
        return $this->connections;
    }

    /**
     * Get total connection count
     */
    public function getConnectionCount(): int
    {
        return $this->connections->count();
    }

    /**
     * Get count of unique connected users
     */
    public function getUniqueUserCount(): int
    {
        return count($this->userConnections);
    }

    /**
     * Broadcast a message to a specific user (all their connections)
     *
     * @param int $userId Target user ID
     * @param array $message Message data to send
     * @return int Number of connections message was sent to
     */
    public function broadcastToUser(int $userId, array $message): int
    {
        $recipients = [];
        $event = $message['event'] ?? '';
        $folderId = (int) ($message['data']['folder_id'] ?? 0);

        foreach ($this->getUserConnections($userId) as $conn) {
            if (!$this->canDeliver($conn) && $event !== 'session_expired') {
                continue;
            }
            if ($event !== 'folder_permission_changed' && $folderId > 0 && !$this->canDeliverToFolder($conn, $folderId, $message)) {
                continue;
            }
            $recipients[] = $conn;
        }

        return $this->sendToRecipients($recipients, $message);
    }

    /**
     * Broadcast a message to all subscribers of a folder
     *
     * @param int $folderId Target folder ID
     * @param array $message Message data to send
     * @param int|null $excludeUserId Optional user ID to exclude from broadcast
     * @return int Number of connections message was sent to
     */
    public function broadcastToFolder(int $folderId, array $message, ?int $excludeUserId = null): int
    {
        $recipients = [];

        foreach ($this->getFolderSubscribers($folderId) as $conn) {
            // Skip excluded user
            if ($excludeUserId !== null && ($conn->userData['user_id'] ?? null) === $excludeUserId) {
                continue;
            }
            if (!$this->canDeliverToFolder($conn, $folderId, $message)) {
                continue;
            }

            $recipients[] = $conn;
        }

        return $this->sendToRecipients($recipients, $message);
    }

    /**
     * Broadcast a message to all subscribers of the knowledge base channel.
     *
     * @param array $message Message data to send
     * @param int|null $excludeUserId Optional user ID to exclude from broadcast
     * @return int Number of connections message was sent to
     */
    public function broadcastToKb(array $message, ?int $excludeUserId = null): int
    {
        $recipients = [];

        foreach ($this->getKbSubscribers() as $conn) {
            if ($excludeUserId !== null && ($conn->userData['user_id'] ?? null) === $excludeUserId) {
                continue;
            }
            if (!$this->canDeliver($conn)) {
                continue;
            }
            if ($this->authValidator !== null) {
                $userData = $conn->userData ?? [];
                $userId = (int) $userData['user_id'];
                $authType = ($userData['auth_method'] ?? null) === 'jwt' ? 'jwt' : 'web';
                $accessible = $this->deliverySessions === null
                    ? $this->authValidator->canAccessKnowledgeBase($userData)
                    : ($this->deliveryKbAccess[$userId][$authType] ??= $this->authValidator->canAccessKnowledgeBase($userData));
                if (!$accessible) {
                    continue;
                }
            }

            $recipients[] = $conn;
        }

        return $this->sendToRecipients($recipients, $message);
    }

    /**
     * Broadcast a message to all connected clients
     *
     * @param array $message Message data to send
     * @param int|null $excludeUserId Optional user ID to exclude from broadcast
     * @return int Number of connections message was sent to
     */
    public function broadcastToAll(array $message, ?int $excludeUserId = null): int
    {
        $recipients = [];
        $folderId = (int) ($message['data']['folder_id'] ?? 0);

        foreach ($this->connections as $conn) {
            // Skip excluded user
            if ($excludeUserId !== null && ($conn->userData['user_id'] ?? null) === $excludeUserId) {
                continue;
            }
            if ($folderId > 0) {
                if (!$this->canDeliverToFolder($conn, $folderId, $message)) {
                    continue;
                }
            } elseif (!$this->canDeliver($conn)) {
                continue;
            }

            $recipients[] = $conn;
        }

        return $this->sendToRecipients($recipients, $message);
    }

    /** Send only after all recipient authorization checks for this event succeed. */
    private function sendToRecipients(array $recipients, array $message): int
    {
        if ($recipients === []) {
            return 0;
        }
        $json = json_encode($message, JSON_THROW_ON_ERROR);
        $apiJson = $json;
        if (($message['event'] ?? '') === 'folder_permission_changed') {
            // A role edit can list folders outside the token scope. Only signal a refresh.
            $message['data'] = [];
            $apiJson = json_encode($message, JSON_THROW_ON_ERROR);
        } elseif (($message['event'] ?? '') === 'item_copied') {
            // Only the destination item was authorized. Do not send the source ID.
            unset($message['data']['item_id']);
            $apiJson = json_encode($message, JSON_THROW_ON_ERROR);
        }
        foreach ($recipients as $conn) {
            $conn->send(($conn->userData['auth_method'] ?? null) === 'jwt' ? $apiJson : $json);
        }
        return count($recipients);
    }

    /** Reconcile each connection with its live, possibly token-scoped folder access. */
    public function refreshUserFolderAccess(int $userId): void
    {
        if ($this->authValidator === null) {
            return;
        }
        unset($this->deliveryFolderIds[$userId], $this->deliveryItemsByUser[$userId], $this->deliveryKbAccess[$userId]);
        foreach ($this->getUserConnections($userId) as $conn) {
            $userData = $conn->userData ?? [];
            $folders = $this->authValidator->accessibleFolderIds($userData);
            $this->syncUserFolderAccess($userId, $folders, $conn);
            if ($this->deliverySessions !== null) {
                $this->deliveryFolderIds[$userId][$this->folderScopeKey($userData)] = $folders;
            }
        }
    }

    /**
     * Get server statistics
     *
     * @return array{total_connections: int, unique_users: int, folder_subscriptions: int, kb_subscriptions: int}
     */
    public function getStats(): array
    {
        return [
            'total_connections' => $this->connections->count(),
            'unique_users' => count($this->userConnections),
            'folder_subscriptions' => count($this->folderSubscriptions),
            'kb_subscriptions' => count($this->kbSubscriptions),
        ];
    }

    /**
     * Sync a user's folder subscriptions against a fresh set of accessible folder IDs.
     *
     * Unsubscribes from any folder no longer in $accessibleFolderIds and updates
     * conn->userData so subsequent permission checks reflect the current state.
     *
     * @param int   $userId              The user whose permissions changed
     * @param int[] $accessibleFolderIds Current authoritative list from DB
     * @param ConnectionInterface|null $specificConn A connection with its own token scope
     */
    public function syncUserFolderAccess(int $userId, array $accessibleFolderIds, ?ConnectionInterface $specificConn = null): void
    {
        // Unsubscribe from every folder the user is no longer allowed to access
        foreach (array_keys($this->folderSubscriptions) as $folderId) {
            if (!in_array((int) $folderId, $accessibleFolderIds, true)) {
                $this->unsubscribeFromFolder($userId, (int) $folderId, $specificConn);
            }
        }

        // Refresh accessible_folders in all active connections of this user
        foreach ($this->getUserConnections($userId) as $conn) {
            if ($specificConn !== null && $conn !== $specificConn) {
                continue;
            }
            if (isset($conn->userData)) {
                $conn->userData['accessible_folders'] = $accessibleFolderIds;
            }
            $view = $this->itemViews[$conn->resourceId] ?? null;
            if ($view !== null && !in_array($view['folder_id'], $accessibleFolderIds, true)) {
                foreach ($this->clearItemViewsForConnection($conn) as $target) {
                    $this->broadcastItemViewersChanged($target['folder_id'], $target['item_id']);
                }
            }
        }
    }

    /**
     * Get list of all active resource IDs (for cleanup purposes)
     *
     * @return int[]
     */
    public function getActiveResourceIds(): array
    {
        $ids = [];
        foreach ($this->connections as $conn) {
            $ids[] = $conn->resourceId;
        }
        return $ids;
    }

    /**
     * Broadcast the current read-only consultation viewer list for one item to all folder subscribers.
     *
     * @param int $folderId Folder the item belongs to
     * @param int $itemId   Item whose viewer list changed
     */
    public function broadcastItemViewersChanged(int $folderId, int $itemId): void
    {
        $this->broadcastToFolder($folderId, [
            'type' => 'event',
            'event' => 'item_viewers_changed',
            'data' => [
                'item_id' => $itemId,
                'folder_id' => $folderId,
                'viewers' => $this->getItemViewers($folderId, $itemId),
                'server_timestamp' => time(),
            ],
            'timestamp' => time(),
        ]);
    }

    /**
     * Broadcast the current viewer list for one KB article to all KB subscribers.
     *
     * @param int $kbId Article whose viewer list changed
     */
    public function broadcastKbViewersChanged(int $kbId): void
    {
        $this->broadcastToKb([
            'type' => 'event',
            'event' => 'kb_viewers_changed',
            'data' => [
                'kb_id' => $kbId,
                'viewers' => $this->getKbViewers($kbId),
                'server_timestamp' => time(),
            ],
            'timestamp' => time(),
        ]);
    }
}
