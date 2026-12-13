<?php

declare(strict_types=1);

use TeampassWebSocket\ConnectionInterface;

/**
 * Minimal WebSocket connection stub for unit tests.
 *
 * Implements the daemon's ConnectionInterface so it can be passed to
 * ConnectionManager without any real network socket.  All messages
 * sent through send() are captured in $sentMessages for assertions.
 */
class MockWsConnection implements ConnectionInterface
{
    /** Unique resource identifier (mirrors Connection::$resourceId). */
    public int $resourceId;

    /** Arbitrary per-connection data (user_id, accessible_folders, …). */
    public array $userData = [];

    /** Folder/channel subscriptions tracked on the connection object. */
    public array $subscriptions = [];

    /** Peer address (mirrors Connection::$remoteAddress). */
    public string $remoteAddress = '127.0.0.1';

    /** Connection and last-pong timestamps (mirror Connection). */
    public ?int $connectedAt = null;
    public ?int $lastPong = null;

    /** Reason of a server-initiated close (mirrors Connection::$closeCause). */
    public ?string $closeCause = null;

    /** All payloads passed to send(), in order of emission. */
    public array $sentMessages = [];

    /** Whether close() was called on this connection. */
    public bool $closed = false;

    public function __construct(int $resourceId, array $userData = [])
    {
        $this->resourceId = $resourceId;
        $this->userData   = $userData;
    }

    public function send(string $data): ConnectionInterface
    {
        $this->sentMessages[] = $data;
        return $this;
    }

    public function close(int $code = 1000): void
    {
        $this->closed = true;
    }
}
