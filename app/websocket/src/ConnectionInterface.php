<?php
declare(strict_types=1);

namespace TeampassWebSocket;

/**
 * Minimal contract of a WebSocket client connection used by the daemon.
 *
 * Implemented by Connection (real socket) and by the unit-test stub
 * MockWsConnection. The daemon also reads and writes the following
 * public properties, declared by every implementation:
 *
 * @property int $resourceId Unique connection identifier
 * @property string $remoteAddress Peer IP address (the reverse proxy in production)
 * @property \Psr\Http\Message\RequestInterface $httpRequest Handshake HTTP request
 * @property array $userData Authenticated user data
 * @property array $subscriptions Folder/channel subscriptions
 * @property int|null $connectedAt Connection timestamp
 * @property int|null $lastPong Last application-level pong timestamp
 * @property string|null $closeCause Reason of a server-initiated close, for the log
 */
interface ConnectionInterface
{
    /**
     * Send a text message to the client. No-op once the connection is closing.
     *
     * @param string $data Message payload
     * @return self
     */
    public function send(string $data): self;

    /**
     * Close the connection with a WebSocket close frame. Idempotent.
     *
     * @param int $code WebSocket close code
     */
    public function close(int $code = 1000): void;
}
