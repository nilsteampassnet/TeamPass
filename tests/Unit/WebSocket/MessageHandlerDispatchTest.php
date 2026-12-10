<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use TeampassWebSocket\AuthValidator;
use TeampassWebSocket\ConnectionManager;
use TeampassWebSocket\Logger;
use TeampassWebSocket\MessageHandler;
use TeampassWebSocket\RateLimiter;

require_once __DIR__ . '/../../Stubs/MockWsConnection.php';

/**
 * Sentinel: every action accepted by MessageHandler::ALLOWED_ACTIONS must have
 * an arm in the dispatch match().
 *
 * The match() has no default arm (the ALLOWED_ACTIONS guard already rejects
 * unknown actions), so an action added to the list without its arm would
 * throw UnhandledMatchError at runtime and drop the client connection.
 *
 * The connection is unauthenticated and the message carries no payload, so
 * every handler returns early without touching the database.
 */
class MessageHandlerDispatchTest extends TestCase
{
    private string $logFile;

    protected function setUp(): void
    {
        $this->logFile = sys_get_temp_dir() . '/tp_ws_dispatch_test_' . getmypid() . '.log';
    }

    protected function tearDown(): void
    {
        if (is_file($this->logFile)) {
            unlink($this->logFile);
        }
    }

    public function testEveryAllowedActionIsDispatched(): void
    {
        $actions = (new ReflectionClassConstant(MessageHandler::class, 'ALLOWED_ACTIONS'))->getValue();
        $this->assertNotEmpty($actions);

        // AuthValidator loads the JWT key from the installation; no handler
        // reaches it on these early-return paths.
        $authValidator = (new ReflectionClass(AuthValidator::class))->newInstanceWithoutConstructor();

        foreach ($actions as $index => $action) {
            // A fresh rate limiter per action keeps the dispatch under the limit.
            $handler = new MessageHandler(
                new ConnectionManager(),
                new RateLimiter(),
                new Logger($this->logFile, 'error'),
                $authValidator
            );

            try {
                $response = $handler->handle(new MockWsConnection($index + 1), ['action' => $action]);
            } catch (\UnhandledMatchError $e) {
                $this->fail("Action '$action' is in ALLOWED_ACTIONS but has no dispatch arm");
            }

            if ($response !== null) {
                $this->assertNotSame(
                    'unknown_action',
                    $response['error_code'] ?? null,
                    "Action '$action' was rejected as unknown"
                );
            }
        }
    }

    public function testUnknownActionIsRejected(): void
    {
        $handler = new MessageHandler(
            new ConnectionManager(),
            new RateLimiter(),
            new Logger($this->logFile, 'error'),
            (new ReflectionClass(AuthValidator::class))->newInstanceWithoutConstructor()
        );

        $response = $handler->handle(new MockWsConnection(1), ['action' => 'not_an_action']);

        $this->assertIsArray($response);
        $this->assertSame('unknown_action', $response['error_code'] ?? null);
    }
}
