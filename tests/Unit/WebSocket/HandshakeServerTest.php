<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Ratchet\RFC6455\Messaging\Frame;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use TeampassWebSocket\ConnectionInterface;
use TeampassWebSocket\HandshakeServer;
use TeampassWebSocket\WebSocketServer;

require_once __DIR__ . '/../../Stubs/FakeSocketConnection.php';

/**
 * WebSocketServer double recording the lifecycle callbacks.
 * The parent constructor is skipped: none of its dependencies are used.
 */
class RecordingWebSocketServer extends WebSocketServer
{
    /** @var list<array{0: string, 1: mixed}> */
    public array $calls = [];

    /** When set, onMessage throws this exception. */
    public ?Throwable $throwOnMessage = null;

    /** When true, onOpen closes the connection (simulates an auth failure). */
    public bool $closeOnOpen = false;

    public function __construct()
    {
    }

    public function onOpen(ConnectionInterface $conn): void
    {
        $this->calls[] = ['open', $conn->resourceId];
        if ($this->closeOnOpen) {
            $conn->send('{"type":"error"}');
            $conn->close();
        }
    }

    public function onMessage(ConnectionInterface $conn, string $msg): void
    {
        if ($this->throwOnMessage !== null) {
            throw $this->throwOnMessage;
        }
        $this->calls[] = ['message', $msg];
    }

    public function onClose(ConnectionInterface $conn): void
    {
        $this->calls[] = ['close', $conn->resourceId];
    }

    public function onError(ConnectionInterface $conn, Throwable $e): void
    {
        $this->calls[] = ['error', $e->getMessage()];
        $conn->close();
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map(static fn (array $c): string => $c[0], $this->calls);
    }
}

/**
 * Unit tests for the Ratchet-free handshake + framing layer
 * (TeampassWebSocket\HandshakeServer and TeampassWebSocket\Connection).
 */
class HandshakeServerTest extends TestCase
{
    /** RFC 6455 section 1.3 example key and its expected accept value */
    private const KEY = 'dGhlIHNhbXBsZSBub25jZQ==';
    private const ACCEPT = 's3pPLMBiTxaQ9kYGzzhZRbK+xOo=';

    private FakeSocketServer $server;
    private RecordingWebSocketServer $app;

    protected function setUp(): void
    {
        $this->server = new FakeSocketServer();
        $this->app = new RecordingWebSocketServer();
        new HandshakeServer($this->server, $this->app, 1024);
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function connect(string $remote = 'tcp://127.0.0.1:50000'): FakeSocketConnection
    {
        $socket = new FakeSocketConnection($remote);
        $this->server->emit('connection', [$socket]);
        return $socket;
    }

    private function upgradeRequest(array $extraHeaders = []): string
    {
        $headers = array_merge([
            'Host' => 'teampass.local',
            'Upgrade' => 'websocket',
            'Connection' => 'Upgrade',
            'Sec-WebSocket-Key' => self::KEY,
            'Sec-WebSocket-Version' => '13',
            'Cookie' => 'PHPSESSID=abc; other=1',
        ], $extraHeaders);

        $raw = "GET /ws?token=t0k3n HTTP/1.1\r\n";
        foreach ($headers as $name => $value) {
            if ($value !== null) {
                $raw .= $name . ': ' . $value . "\r\n";
            }
        }
        return $raw . "\r\n";
    }

    private function clientFrame(string $payload, int $opcode = Frame::OP_TEXT, bool $final = true): string
    {
        return (new Frame($payload, $final, $opcode))->maskPayload()->getContents();
    }

    /** Split what the server wrote after the 101 response into frames. */
    private function serverFrames(FakeSocketConnection $socket): array
    {
        $pos = strpos($socket->written, "\r\n\r\n");
        $this->assertNotFalse($pos, 'No HTTP response head written');
        $bytes = substr($socket->written, $pos + 4);

        $frames = [];
        while ($bytes !== '') {
            $frame = new Frame();
            $frame->addBuffer($bytes);
            $this->assertTrue($frame->isCoalesced(), 'Truncated server frame');
            $this->assertFalse($frame->isMasked(), 'Server frames must not be masked');
            $bytes = $frame->extractOverflow();
            $frames[] = $frame;
        }
        return $frames;
    }

    private function upgraded(): FakeSocketConnection
    {
        $socket = $this->connect();
        $socket->receive($this->upgradeRequest());
        $this->assertStringStartsWith('HTTP/1.1 101', $socket->written);
        return $socket;
    }

    // =========================================================================
    // Handshake
    // =========================================================================

    public function testValidUpgradeAnswers101WithAcceptKey(): void
    {
        $socket = $this->upgraded();

        $this->assertStringContainsString('Sec-WebSocket-Accept: ' . self::ACCEPT, $socket->written);
        $this->assertStringNotContainsStringIgnoringCase('X-Powered-By', $socket->written);
        $this->assertFalse($socket->ended);
        $this->assertSame(['open'], $this->app->names());
    }

    public function testRequestAndAddressAreExposedOnConnection(): void
    {
        $captured = null;
        $app = new class extends RecordingWebSocketServer {
            public ?ConnectionInterface $last = null;
            public function onOpen(ConnectionInterface $conn): void
            {
                $this->last = $conn;
            }
        };
        $server = new FakeSocketServer();
        new HandshakeServer($server, $app, 1024);
        $socket = new FakeSocketConnection('tcp://[::1]:5555');
        $server->emit('connection', [$socket]);
        $socket->receive($this->upgradeRequest());

        $captured = $app->last;
        $this->assertNotNull($captured);
        $this->assertSame('::1', $captured->remoteAddress);
        $this->assertSame('token=t0k3n', $captured->httpRequest->getUri()->getQuery());
        $this->assertSame(['PHPSESSID=abc; other=1'], $captured->httpRequest->getHeader('Cookie'));
    }

    public function testHeadSplitAcrossChunksStillUpgrades(): void
    {
        $socket = $this->connect();
        foreach (str_split($this->upgradeRequest(), 7) as $chunk) {
            $socket->receive($chunk);
        }

        $this->assertStringStartsWith('HTTP/1.1 101', $socket->written);
        $this->assertSame(['open'], $this->app->names());
    }

    public function testMissingUpgradeHeaderIsRefused(): void
    {
        $socket = $this->connect();
        $socket->receive($this->upgradeRequest(['Upgrade' => null]));

        $this->assertStringNotContainsString(' 101 ', $socket->written);
        $this->assertTrue($socket->ended);
        $this->assertSame([], $this->app->names());
    }

    public function testUnsupportedVersionIsRefused(): void
    {
        $socket = $this->connect();
        $socket->receive($this->upgradeRequest(['Sec-WebSocket-Version' => '8']));

        $this->assertStringNotContainsString(' 101 ', $socket->written);
        $this->assertTrue($socket->ended);
    }

    public function testRequestedSubprotocolIsRefused(): void
    {
        $socket = $this->connect();
        $socket->receive($this->upgradeRequest(['Sec-WebSocket-Protocol' => 'chat']));

        $this->assertStringNotContainsString(' 101 ', $socket->written);
        $this->assertTrue($socket->ended);
    }

    public function testOversizedHeadIsRejectedWith413(): void
    {
        $socket = $this->connect();
        $socket->receive("GET /ws HTTP/1.1\r\nX-Pad: " . str_repeat('a', HandshakeServer::MAX_HEAD_BYTES));

        $this->assertStringStartsWith('HTTP/1.1 413', $socket->written);
        $this->assertTrue($socket->ended);
    }

    public function testCompleteButOversizedHeadIsRejectedWith413(): void
    {
        $socket = $this->connect();
        $socket->receive($this->upgradeRequest(['X-Pad' => str_repeat('a', HandshakeServer::MAX_HEAD_BYTES)]));

        $this->assertStringStartsWith('HTTP/1.1 413', $socket->written);
    }

    public function testGarbageHeadIsRejectedWith400(): void
    {
        $socket = $this->connect();
        $socket->receive("\x16\x03\x01garbage\r\n\r\n");

        $this->assertStringStartsWith('HTTP/1.1 400', $socket->written);
        $this->assertTrue($socket->ended);
        $this->assertSame([], $this->app->names());
    }

    public function testCloseBeforeHandshakeDoesNotCallOnClose(): void
    {
        $socket = $this->connect();
        $socket->receive('GET /ws HTTP/1.1');
        $socket->close();

        $this->assertSame([], $this->app->names());
    }

    public function testResourceIdsAreUniqueAndIncreasing(): void
    {
        $this->upgraded();
        $this->upgraded();
        $this->upgraded();

        $this->assertSame([['open', 1], ['open', 2], ['open', 3]], $this->app->calls);
    }

    public function testHostFromAddress(): void
    {
        $this->assertSame('10.0.0.5', HandshakeServer::hostFromAddress('tcp://10.0.0.5:5555'));
        $this->assertSame('::1', HandshakeServer::hostFromAddress('tcp://[::1]:5555'));
        $this->assertSame('192.168.1.2', HandshakeServer::hostFromAddress('192.168.1.2:80'));
        $this->assertSame('', HandshakeServer::hostFromAddress(null));
    }

    public function testHandshakeTimeoutClosesIdleSocket(): void
    {
        $callback = null;
        $loop = $this->createMock(LoopInterface::class);
        $loop->method('addTimer')->willReturnCallback(
            function (float $interval, callable $cb) use (&$callback): TimerInterface {
                $this->assertSame(HandshakeServer::HANDSHAKE_TIMEOUT_SEC, $interval);
                $callback = $cb;
                return $this->createMock(TimerInterface::class);
            }
        );
        $server = new FakeSocketServer();
        new HandshakeServer($server, $this->app, 1024, $loop);
        $socket = new FakeSocketConnection();
        $server->emit('connection', [$socket]);
        $socket->receive('GET /ws HTTP/1.1');

        $this->assertNotNull($callback);
        $callback();
        $this->assertTrue($socket->closed);
    }

    public function testHandshakeTimeoutIsCancelledAfterUpgrade(): void
    {
        $loop = $this->createMock(LoopInterface::class);
        $loop->method('addTimer')->willReturn($this->createMock(TimerInterface::class));
        $loop->expects($this->once())->method('cancelTimer');
        $server = new FakeSocketServer();
        new HandshakeServer($server, $this->app, 1024, $loop);
        $socket = new FakeSocketConnection();
        $server->emit('connection', [$socket]);
        $socket->receive($this->upgradeRequest());

        $this->assertStringStartsWith('HTTP/1.1 101', $socket->written);
    }

    // =========================================================================
    // Framing
    // =========================================================================

    public function testMaskedTextFrameReachesOnMessage(): void
    {
        $socket = $this->upgraded();
        $socket->receive($this->clientFrame('{"action":"ping"}'));

        $this->assertSame(['message', '{"action":"ping"}'], $this->app->calls[1]);
    }

    public function testFrameInSameChunkAsHeadIsDelivered(): void
    {
        $socket = $this->connect();
        $socket->receive($this->upgradeRequest() . $this->clientFrame('hello'));

        $this->assertSame([['open', 1], ['message', 'hello']], $this->app->calls);
    }

    public function testFragmentedMessageIsReassembled(): void
    {
        $socket = $this->upgraded();
        $socket->receive($this->clientFrame('{"a":', Frame::OP_TEXT, false));
        $socket->receive($this->clientFrame('1}', Frame::OP_CONTINUE, true));

        $this->assertSame(['message', '{"a":1}'], $this->app->calls[1]);
    }

    public function testFrameSplitAcrossChunksIsReassembled(): void
    {
        $socket = $this->upgraded();
        foreach (str_split($this->clientFrame('split payload'), 3) as $chunk) {
            $socket->receive($chunk);
        }

        $this->assertSame(['message', 'split payload'], $this->app->calls[1]);
    }

    public function testSendWritesUnmaskedTextFrame(): void
    {
        $app = new class extends RecordingWebSocketServer {
            public function onMessage(ConnectionInterface $conn, string $msg): void
            {
                $conn->send('echo:' . $msg);
            }
        };
        $server = new FakeSocketServer();
        new HandshakeServer($server, $app, 1024);
        $socket = new FakeSocketConnection();
        $server->emit('connection', [$socket]);
        $socket->receive($this->upgradeRequest());
        $socket->receive($this->clientFrame('x'));

        $frames = $this->serverFrames($socket);
        $this->assertCount(1, $frames);
        $this->assertSame(Frame::OP_TEXT, $frames[0]->getOpcode());
        $this->assertSame('echo:x', $frames[0]->getPayload());
    }

    public function testUnmaskedClientFrameClosesWithProtocolError(): void
    {
        $socket = $this->upgraded();
        $socket->receive((new Frame('nope'))->getContents());

        $frames = $this->serverFrames($socket);
        $this->assertSame(Frame::OP_CLOSE, end($frames)->getOpcode());
        $this->assertSame(Frame::CLOSE_PROTOCOL, unpack('n', substr(end($frames)->getPayload(), 0, 2))[1]);
        $this->assertTrue($socket->ended);
        $this->assertSame(['open', 'close'], $this->app->names());
    }

    public function testPingIsAnsweredWithPong(): void
    {
        $socket = $this->upgraded();
        $socket->receive($this->clientFrame('beat', Frame::OP_PING));

        $frames = $this->serverFrames($socket);
        $this->assertSame(Frame::OP_PONG, $frames[0]->getOpcode());
        $this->assertSame('beat', $frames[0]->getPayload());
        $this->assertFalse($socket->ended);
    }

    public function testClientCloseIsEchoedAndOnCloseCalledOnce(): void
    {
        $socket = $this->upgraded();
        $socket->receive($this->clientFrame(pack('n', Frame::CLOSE_NORMAL), Frame::OP_CLOSE));
        $socket->close();

        $frames = $this->serverFrames($socket);
        $this->assertSame(Frame::OP_CLOSE, $frames[0]->getOpcode());
        $this->assertSame(Frame::CLOSE_NORMAL, unpack('n', $frames[0]->getPayload())[1]);
        $this->assertSame(['open', 'close'], $this->app->names());
    }

    public function testCloseFromOnOpenSendsErrorThenCloseFrame(): void
    {
        $this->app->closeOnOpen = true;
        $socket = $this->connect();
        $socket->receive($this->upgradeRequest() . $this->clientFrame('ignored'));

        $frames = $this->serverFrames($socket);
        $this->assertCount(2, $frames);
        $this->assertSame('{"type":"error"}', $frames[0]->getPayload());
        $this->assertSame(Frame::OP_CLOSE, $frames[1]->getOpcode());
        $this->assertSame(['open', 'close'], $this->app->names(), 'Data after close must be ignored');
    }

    public function testSendAfterCloseWritesNothing(): void
    {
        $conn = null;
        $app = new class extends RecordingWebSocketServer {
            public ?ConnectionInterface $last = null;
            public function onOpen(ConnectionInterface $conn): void
            {
                $this->last = $conn;
            }
        };
        $server = new FakeSocketServer();
        new HandshakeServer($server, $app, 1024);
        $socket = new FakeSocketConnection();
        $server->emit('connection', [$socket]);
        $socket->receive($this->upgradeRequest());
        $conn = $app->last;
        $this->assertNotNull($conn);

        $conn->close();
        $before = $socket->written;
        $conn->send('late');
        $conn->close();

        $this->assertSame($before, $socket->written);
    }

    public function testExceptionInHandlerIsRoutedToOnError(): void
    {
        $this->app->throwOnMessage = new TypeError('boom');
        $socket = $this->upgraded();
        $socket->receive($this->clientFrame('x'));

        $this->assertContains(['error', 'boom'], $this->app->calls);
        $this->assertTrue($socket->ended);
    }

    public function testMessageAboveProtocolCapClosesWith1009(): void
    {
        $socket = $this->upgraded();
        $socket->receive($this->clientFrame(str_repeat('a', 2048)));

        $frames = $this->serverFrames($socket);
        $this->assertSame(Frame::OP_CLOSE, $frames[0]->getOpcode());
        $this->assertSame(Frame::CLOSE_TOO_BIG, unpack('n', substr($frames[0]->getPayload(), 0, 2))[1]);
        $this->assertSame(['open', 'close'], $this->app->names());
    }

    public function testMessageBelowProtocolCapIsDelivered(): void
    {
        $socket = $this->upgraded();
        $socket->receive($this->clientFrame(str_repeat('a', 1000)));

        $this->assertSame(['message', str_repeat('a', 1000)], $this->app->calls[1]);
    }

    public function testInvalidUtf8TextClosesWith1007(): void
    {
        $socket = $this->upgraded();
        $socket->receive($this->clientFrame("\xC3\x28"));

        $frames = $this->serverFrames($socket);
        $this->assertSame(Frame::CLOSE_BAD_PAYLOAD, unpack('n', substr($frames[0]->getPayload(), 0, 2))[1]);
        $this->assertSame(['open', 'close'], $this->app->names());
    }
}
