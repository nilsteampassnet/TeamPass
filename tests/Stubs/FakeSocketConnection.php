<?php

declare(strict_types=1);

use Evenement\EventEmitter;
use React\Socket\ConnectionInterface;
use React\Socket\ServerInterface;
use React\Stream\WritableStreamInterface;

/**
 * In-memory React socket for WebSocket handshake/framing tests.
 *
 * Everything written by the server is appended to $written; end() and
 * close() emit a single 'close' event, like a real React connection.
 */
class FakeSocketConnection extends EventEmitter implements ConnectionInterface
{
    /** Bytes written by the server, in order. */
    public string $written = '';

    /** Whether end() was called. */
    public bool $ended = false;

    /** Whether the connection is closed. */
    public bool $closed = false;

    private string $remoteAddress;

    public function __construct(string $remoteAddress = 'tcp://127.0.0.1:50000')
    {
        $this->remoteAddress = $remoteAddress;
    }

    /** Simulate bytes arriving from the client. */
    public function receive(string $data): void
    {
        $this->emit('data', [$data]);
    }

    public function getRemoteAddress()
    {
        return $this->remoteAddress;
    }

    public function getLocalAddress()
    {
        return 'tcp://127.0.0.1:8080';
    }

    public function isReadable()
    {
        return !$this->closed;
    }

    public function pause()
    {
    }

    public function resume()
    {
    }

    public function pipe(WritableStreamInterface $dest, array $options = array())
    {
        return $dest;
    }

    public function isWritable()
    {
        return !$this->closed && !$this->ended;
    }

    public function write($data)
    {
        if ($this->closed || $this->ended) {
            return false;
        }
        $this->written .= $data;
        return true;
    }

    public function end($data = null)
    {
        if ($data !== null) {
            $this->write($data);
        }
        $this->ended = true;
        $this->close();
    }

    public function close()
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->emit('close');
    }
}

/**
 * Listening-socket stub: tests emit 'connection' by hand.
 */
class FakeSocketServer extends EventEmitter implements ServerInterface
{
    public function getAddress()
    {
        return 'tcp://127.0.0.1:8080';
    }

    public function pause()
    {
    }

    public function resume()
    {
    }

    public function close()
    {
    }
}
