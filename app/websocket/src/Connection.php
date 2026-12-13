<?php
declare(strict_types=1);

namespace TeampassWebSocket;

use Psr\Http\Message\RequestInterface;
use Ratchet\RFC6455\Messaging\CloseFrameChecker;
use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\FrameInterface;
use Ratchet\RFC6455\Messaging\MessageBuffer;
use Ratchet\RFC6455\Messaging\MessageInterface;
use React\Socket\ConnectionInterface as SocketConnection;

/**
 * One upgraded WebSocket connection: RFC 6455 framing over a React socket.
 *
 * Frame parsing, unmasking, fragmentation, UTF-8 and size checks are done by
 * ratchet/rfc6455's MessageBuffer. This class only answers control frames and
 * writes outgoing text frames.
 */
final class Connection implements ConnectionInterface
{
    public int $resourceId;
    public string $remoteAddress;
    public RequestInterface $httpRequest;

    public array $userData = [];
    public array $subscriptions = [];
    public ?int $connectedAt = null;
    public ?int $lastPong = null;
    public ?string $closeCause = null;

    private SocketConnection $socket;
    private MessageBuffer $buffer;
    private bool $closing = false;

    /**
     * @param SocketConnection $socket Underlying TCP connection (handshake already answered)
     * @param int $resourceId Unique connection identifier
     * @param string $remoteAddress Peer IP address
     * @param RequestInterface $request Handshake HTTP request
     * @param callable $onMessage fn(Connection $conn, string $payload): void
     * @param int $maxMessageBytes Protocol-level message size cap (close 1009 above it)
     */
    public function __construct(
        SocketConnection $socket,
        int $resourceId,
        string $remoteAddress,
        RequestInterface $request,
        callable $onMessage,
        int $maxMessageBytes
    ) {
        $this->socket = $socket;
        $this->resourceId = $resourceId;
        $this->remoteAddress = $remoteAddress;
        $this->httpRequest = $request;

        $this->buffer = new MessageBuffer(
            new CloseFrameChecker(),
            function (MessageInterface $msg) use ($onMessage): void {
                $onMessage($this, $msg->getPayload());
            },
            function (FrameInterface $frame): void {
                $this->onControlFrame($frame);
            },
            true,
            null,
            $maxMessageBytes,
            $maxMessageBytes
        );
    }

    /**
     * Feed raw socket bytes received after the handshake into the frame parser.
     *
     * @param string $data Raw bytes
     */
    public function handleData(string $data): void
    {
        if ($this->closing) {
            return;
        }

        $this->buffer->onData($data);
    }

    /**
     * {@inheritdoc}
     */
    public function send(string $data): self
    {
        if (!$this->closing) {
            $this->socket->write((new Frame($data, true, Frame::OP_TEXT))->getContents());
        }

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function close(int $code = Frame::CLOSE_NORMAL): void
    {
        $this->closeWithFrame(new Frame(pack('n', $code), true, Frame::OP_CLOSE));
    }

    /**
     * Whether close() was called or a close frame was received.
     *
     * @return bool
     */
    public function isClosing(): bool
    {
        return $this->closing;
    }

    /**
     * Send a close frame and end the socket (write + half-close).
     *
     * @param FrameInterface $frame Close frame to send
     */
    private function closeWithFrame(FrameInterface $frame): void
    {
        if ($this->closing) {
            return;
        }

        $this->closing = true;
        $this->socket->end($frame->getContents());
    }

    /**
     * Handle a control frame. MessageBuffer also routes its own protocol-error
     * close frames (invalid UTF-8, oversize, bad opcode...) through here.
     *
     * @param FrameInterface $frame Control frame
     */
    private function onControlFrame(FrameInterface $frame): void
    {
        switch ($frame->getOpcode()) {
            case Frame::OP_CLOSE:
                $this->closeWithFrame($frame);
                break;
            case Frame::OP_PING:
                if (!$this->closing) {
                    $this->socket->write((new Frame($frame->getPayload(), true, Frame::OP_PONG))->getContents());
                }
                break;
            case Frame::OP_PONG:
                // Liveness uses the application-level JSON ping/pong instead.
                break;
        }
    }
}
