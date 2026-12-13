<?php
declare(strict_types=1);

namespace TeampassWebSocket;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Message;
use GuzzleHttp\Psr7\Response;
use Ratchet\RFC6455\Handshake\RequestVerifier;
use Ratchet\RFC6455\Handshake\ServerNegotiator;
use React\EventLoop\LoopInterface;
use React\Socket\ConnectionInterface as SocketConnection;
use React\Socket\ServerInterface;
use Throwable;

/**
 * Accepts TCP connections, performs the RFC 6455 opening handshake and hands
 * upgraded connections to WebSocketServer.
 *
 * Replaces the Ratchet IoServer -> HttpServer -> WsServer stack: only the
 * protocol library (ratchet/rfc6455) is used, no Ratchet framework class.
 */
final class HandshakeServer
{
    /** Maximum size of the HTTP request head (request line + headers) */
    public const MAX_HEAD_BYTES = 8192;

    /** Seconds a client gets to complete the HTTP handshake */
    public const HANDSHAKE_TIMEOUT_SEC = 10.0;

    private WebSocketServer $app;
    private ?LoopInterface $loop;
    private int $maxMessageBytes;
    private ServerNegotiator $negotiator;
    private int $nextResourceId = 0;

    /**
     * @param ServerInterface $socketServer Listening socket
     * @param WebSocketServer $app Application callbacks (onOpen/onMessage/onClose/onError)
     * @param int $maxMessageBytes Protocol-level message size cap
     * @param LoopInterface|null $loop Event loop for the handshake timeout (null disables it)
     */
    public function __construct(
        ServerInterface $socketServer,
        WebSocketServer $app,
        int $maxMessageBytes,
        ?LoopInterface $loop = null
    ) {
        $this->app = $app;
        $this->loop = $loop;
        $this->maxMessageBytes = $maxMessageBytes;

        // No subprotocol is offered: a client asking for one is refused (Ratchet parity).
        $this->negotiator = new ServerNegotiator(new RequestVerifier(), new HttpFactory());
        $this->negotiator->setStrictSubProtocolCheck(true);

        $socketServer->on('connection', function (SocketConnection $socket): void {
            $this->onSocket($socket);
        });
    }

    /**
     * Extract the host part of a React address ("tcp://[::1]:5555" -> "::1").
     *
     * @param string|null $uri Address as returned by getRemoteAddress()
     * @return string
     */
    public static function hostFromAddress(?string $uri): string
    {
        if ($uri === null || $uri === '') {
            return '';
        }

        $host = parse_url((strpos($uri, '://') === false ? 'tcp://' : '') . $uri, PHP_URL_HOST);

        return trim((string) $host, '[]');
    }

    /**
     * Wire one accepted TCP connection.
     *
     * @param SocketConnection $socket Accepted connection
     */
    private function onSocket(SocketConnection $socket): void
    {
        $resourceId = ++$this->nextResourceId;
        $remoteAddress = self::hostFromAddress($socket->getRemoteAddress());
        $head = '';
        /** @var Connection|null $conn */
        $conn = null;
        $done = false;

        $timer = null;
        if ($this->loop !== null) {
            $timer = $this->loop->addTimer(self::HANDSHAKE_TIMEOUT_SEC, function () use (&$conn, $socket): void {
                if ($conn === null) {
                    $socket->close();
                }
            });
        }
        $cancelTimer = function () use (&$timer): void {
            if ($timer !== null && $this->loop !== null) {
                $this->loop->cancelTimer($timer);
                $timer = null;
            }
        };

        $socket->on('data', function (string $data) use (&$head, &$conn, &$done, $socket, $resourceId, $remoteAddress, $cancelTimer): void {
            if ($conn !== null) {
                $current = $conn;
                $this->guard($current, function () use ($current, $data): void {
                    $current->handleData($data);
                });
                return;
            }
            if ($done) {
                return;
            }

            $head .= $data;
            $eom = strpos($head, "\r\n\r\n");
            if ($eom === false) {
                if (strlen($head) > self::MAX_HEAD_BYTES) {
                    $done = true;
                    $this->reject($socket, 413);
                }
                return;
            }
            if ($eom + 4 > self::MAX_HEAD_BYTES) {
                $done = true;
                $this->reject($socket, 413);
                return;
            }

            $rest = (string) substr($head, $eom + 4);
            $rawHead = substr($head, 0, $eom + 4);
            $head = '';
            $done = true;

            try {
                $request = Message::parseRequest($rawHead);
            } catch (Throwable $e) {
                $this->reject($socket, 400);
                return;
            }

            // rfc6455 adds "X-Powered-By: Ratchet": do not advertise the stack.
            $response = $this->negotiator->handshake($request)->withoutHeader('X-Powered-By');
            if ($response->getStatusCode() !== 101) {
                $socket->end(Message::toString($response));
                return;
            }

            $cancelTimer();
            $socket->write(Message::toString($response));

            $newConn = new Connection(
                $socket,
                $resourceId,
                $remoteAddress,
                $request,
                function (Connection $c, string $payload): void {
                    $this->guard($c, function () use ($c, $payload): void {
                        $this->app->onMessage($c, $payload);
                    });
                },
                $this->maxMessageBytes
            );
            $conn = $newConn;

            $this->guard($newConn, function () use ($newConn): void {
                $this->app->onOpen($newConn);
            });

            // Bytes that arrived in the same TCP chunk as the HTTP head
            if ($rest !== '' && !$newConn->isClosing()) {
                $this->guard($newConn, function () use ($newConn, $rest): void {
                    $newConn->handleData($rest);
                });
            }
        });

        $socket->on('close', function () use (&$conn, $cancelTimer): void {
            $cancelTimer();
            if ($conn === null) {
                return;
            }
            $closed = $conn;
            $conn = null;
            try {
                $this->app->onClose($closed);
            } catch (Throwable $e) {
                $this->app->onError($closed, $e);
            }
        });

        $socket->on('error', function (Throwable $e) use (&$conn, $socket): void {
            if ($conn !== null) {
                $this->app->onError($conn, $e);
                return;
            }
            $socket->close();
        });
    }

    /**
     * Run a callback and route any exception to WebSocketServer::onError,
     * so a failing handler never stops the daemon.
     *
     * @param Connection $conn Connection the callback runs for
     * @param callable $fn Callback
     */
    private function guard(Connection $conn, callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            $this->app->onError($conn, $e);
        }
    }

    /**
     * Answer a failed handshake with a bare HTTP status and close.
     *
     * @param SocketConnection $socket Connection to reject
     * @param int $status HTTP status code
     */
    private function reject(SocketConnection $socket, int $status): void
    {
        $socket->end(Message::toString(new Response($status, ['Connection' => 'close'])));
    }
}
