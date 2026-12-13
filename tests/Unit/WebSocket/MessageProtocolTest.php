<?php
declare(strict_types=1);

/**
 * Part of TeamPass, a collaborative passwords manager.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace TeamPass\Tests\WebSocket;

use PHPUnit\Framework\TestCase;
use TeampassWebSocket\AuthValidator;
use TeampassWebSocket\ConnectionInterface;
use TeampassWebSocket\ConnectionManager;
use TeampassWebSocket\Logger;
use TeampassWebSocket\MessageHandler;
use TeampassWebSocket\RateLimiter;
use TeampassWebSocket\WebSocketServer;

final class ProtocolConnection implements ConnectionInterface
{
    public int $resourceId = 1;
    public array $messages = [];
    public bool $closed = false;
    public ?int $lastPong = null;
    public array $userData = [];
    public array $subscriptions = [];
    public ?string $closeCause = null;

    /** Capture the server's outbound message for assertions. */
    public function send(string $data): self
    {
        $this->messages[] = json_decode($data, true, flags: JSON_THROW_ON_ERROR);
        return $this;
    }

    /** Record a server-initiated close. */
    public function close(int $code = 1000): void
    {
        $this->closed = true;
    }
}

final class MessageProtocolTest extends TestCase
{
    /** A failed live lookup permits transport heartbeats but suppresses application requests. */
    public function testDatabaseErrorDoesNotRevokeTheConnection(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'tp-ws-');
        self::assertIsString($file);
        try {
            $logger = new Logger($file);
            $auth = $this->createStub(AuthValidator::class);
            $auth->method('isConnectionAuthorized')->willThrowException(
                new \MeekroDBException('fixture-only exception text', 'fixture-only SQL', 1146)
            );
            $connections = new ConnectionManager($auth);
            $limiter = new RateLimiter();
            $server = new WebSocketServer($connections, $auth, new MessageHandler($connections, $limiter, $logger, $auth), $limiter, $logger, []);
            $socket = new ProtocolConnection();
            $connections->addConnection(1, $socket);

            $server->onMessage($socket, '{"action":"get_status","request_id":"status-fixture"}');
            $server->onMessage($socket, '{"action":"ping","request_id":"ping-fixture"}');
            self::assertSame('auth_unavailable', $socket->messages[0]['error_code']);
            self::assertSame('status-fixture', $socket->messages[0]['request_id']);
            self::assertSame('pong', $socket->messages[1]['type']);
            self::assertFalse($socket->closed);
            $log = (string) file_get_contents($file);
            self::assertStringContainsString('"db_error_code":1146', $log);
            self::assertStringNotContainsString('fixture-only', $log);
        } finally {
            unlink($file);
        }
    }

    /** Validate request shapes and continue serving normal actions on the same connection. */
    public function testProtocolRefusesInvalidShapesAndContinuesToServePing(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'tp-ws-');
        self::assertIsString($file);
        try {
            $logger = new Logger($file);
            $connections = new ConnectionManager();
            $auth = $this->createStub(AuthValidator::class);
            $auth->method('isConnectionAuthorized')->willReturn(true);
            $limiter = new RateLimiter();
            $handler = new MessageHandler($connections, $limiter, $logger, $auth);
            $server = new WebSocketServer($connections, $auth, $handler, $limiter, $logger, []);
            $socket = new ProtocolConnection();
            $connections->addConnection(1, $socket);

            $server->onMessage($socket, json_encode(['action' => 'subscribe', 'data' => 'invalid fixture'], JSON_THROW_ON_ERROR));
            $server->onMessage($socket, json_encode(['action' => 'ping', 'request_id' => 'fixture'], JSON_THROW_ON_ERROR));

            self::assertSame('invalid_request', $socket->messages[0]['error_code']);
            self::assertSame('pong', $socket->messages[1]['type']);
            self::assertSame('fixture', $socket->messages[1]['request_id']);
            self::assertFalse($socket->closed);
            self::assertGreaterThan(0, $socket->lastPong);
            self::assertStringNotContainsString('invalid fixture', (string) file_get_contents($file));
        } finally {
            unlink($file);
        }
    }
}
