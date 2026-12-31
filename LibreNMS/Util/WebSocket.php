<?php

/**
 * WebSocket.php
 *
 * Minimal WebSocket client (RFC 6455) for outbound connections
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 */

namespace LibreNMS\Util;

use GuzzleHttp\Utils;
use RuntimeException;

class WebSocket
{
    private const HANDSHAKE_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';
    private const MAX_MESSAGE_SIZE = 16 * 1024 * 1024;

    private const OP_CONTINUATION = 0x0;
    private const OP_TEXT = 0x1;
    private const OP_CLOSE = 0x8;
    private const OP_PING = 0x9;
    private const OP_PONG = 0xA;

    private string $buffer = '';
    private string $fragments = '';
    private bool $open = true;
    private float $lastReceived;

    /**
     * @param  resource  $stream  a stream that has completed the WebSocket handshake
     */
    public function __construct(private $stream)
    {
        stream_set_blocking($this->stream, false);
        $this->lastReceived = microtime(true);
    }

    /**
     * Connect to a ws:// or wss:// url, through the configured proxy if there is one.
     *
     * @throws RuntimeException
     */
    public static function connect(string $url, int $timeout = 10): self
    {
        $parts = parse_url($url);
        $secure = ($parts['scheme'] ?? '') === 'wss';
        if (empty($parts['host']) || (! $secure && ($parts['scheme'] ?? '') !== 'ws')) {
            throw new RuntimeException('Invalid WebSocket url');
        }

        $host = $parts['host'];
        $port = $parts['port'] ?? ($secure ? 443 : 80);
        $stream = self::openStream($host, $port, $secure, $timeout);

        $key = base64_encode(random_bytes(16));
        $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $hostHeader = isset($parts['port']) ? "$host:$port" : $host;
        fwrite($stream, "GET $path HTTP/1.1\r\nHost: $hostHeader\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\n\r\n");

        [$status, $headers] = self::readHttpResponse($stream);
        $accept = base64_encode(sha1($key . self::HANDSHAKE_GUID, true));
        if ($status !== 101 || ($headers['sec-websocket-accept'] ?? '') !== $accept) {
            fclose($stream);

            throw new RuntimeException("WebSocket handshake with $host failed (HTTP $status)");
        }

        return new self($stream);
    }

    /**
     * @return resource for stream_select()
     */
    public function stream()
    {
        return $this->stream;
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    public function secondsSinceReceived(): float
    {
        return microtime(true) - $this->lastReceived;
    }

    public function send(string $text): void
    {
        $this->sendFrame(self::OP_TEXT, $text);
    }

    public function ping(): void
    {
        $this->sendFrame(self::OP_PING, '');
    }

    public function close(): void
    {
        if ($this->open) {
            $this->sendFrame(self::OP_CLOSE, pack('n', 1000));
        }
        $this->disconnect();
    }

    /**
     * Read what has arrived without waiting, answering pings on the way.
     *
     * @return list<string> complete text messages
     */
    public function receive(): array
    {
        if (! $this->open) {
            return [];
        }

        while (is_string($data = fread($this->stream, 65536)) && $data !== '') {
            $this->buffer .= $data;
            $this->lastReceived = microtime(true);
        }
        $ended = feof($this->stream);

        $messages = [];
        while ($this->open && ($frame = $this->nextFrame()) !== null) {
            [$final, $opcode, $payload] = $frame;

            if ($opcode === self::OP_PING) {
                $this->sendFrame(self::OP_PONG, $payload);
            } elseif ($opcode === self::OP_CLOSE) {
                $this->close();
            } elseif ($opcode === self::OP_TEXT || $opcode === self::OP_CONTINUATION) {
                $this->fragments .= $payload;
                if (strlen($this->fragments) > self::MAX_MESSAGE_SIZE) {
                    $this->disconnect();
                } elseif ($final) {
                    $messages[] = $this->fragments;
                    $this->fragments = '';
                }
            }
        }

        if ($ended) {
            $this->disconnect();
        }

        return $messages;
    }

    /**
     * @return array{bool, int, string}|null final, opcode, payload
     */
    private function nextFrame(): ?array
    {
        if (strlen($this->buffer) < 2) {
            return null;
        }

        $first = ord($this->buffer[0]);
        $length = ord($this->buffer[1]) & 0x7F;
        $offset = 2;
        if ($length >= 126) {
            [$format, $size] = $length === 126 ? ['n', 2] : ['J', 8];
            if (strlen($this->buffer) < $offset + $size) {
                return null;
            }
            $length = unpack($format, $this->buffer, $offset)[1];
            $offset += $size;
        }

        // servers never mask frames
        if (ord($this->buffer[1]) & 0x80 || $length < 0 || $length > self::MAX_MESSAGE_SIZE) {
            $this->disconnect();

            return null;
        }

        if (strlen($this->buffer) < $offset + $length) {
            return null;
        }

        $payload = substr($this->buffer, $offset, $length);
        $this->buffer = substr($this->buffer, $offset + $length);

        return [(bool) ($first & 0x80), $first & 0x0F, $payload];
    }

    private function sendFrame(int $opcode, string $payload): void
    {
        if (! $this->open) {
            return;
        }

        $length = strlen($payload);
        $header = chr(0x80 | $opcode);
        if ($length < 126) {
            $header .= chr(0x80 | $length);
        } elseif ($length < 65536) {
            $header .= chr(0x80 | 126) . pack('n', $length);
        } else {
            $header .= chr(0x80 | 127) . pack('J', $length);
        }

        $mask = random_bytes(4);
        $frame = $header . $mask . ($payload ^ str_pad('', $length, $mask));

        stream_set_blocking($this->stream, true);
        $written = @fwrite($this->stream, $frame);
        if ($written !== strlen($frame)) {
            $this->disconnect();

            return;
        }
        stream_set_blocking($this->stream, false);
    }

    private function disconnect(): void
    {
        if ($this->open) {
            $this->open = false;
            fclose($this->stream);
        }
    }

    /**
     * @return resource
     */
    private static function openStream(string $host, int $port, bool $secure, int $timeout)
    {
        $proxy = self::proxyFor($host, $secure);
        $address = $proxy === null ? "tcp://$host:$port" : $proxy['address'];
        $context = stream_context_create(['ssl' => ['peer_name' => $host, 'SNI_enabled' => true]]);

        $stream = @stream_socket_client($address, $errno, $error, $timeout, STREAM_CLIENT_CONNECT, $context);
        if ($stream === false) {
            throw new RuntimeException("Could not connect to $host: $error");
        }
        stream_set_timeout($stream, $timeout);

        if ($proxy !== null) {
            fwrite($stream, "CONNECT $host:$port HTTP/1.1\r\nHost: $host:$port\r\n{$proxy['auth']}\r\n");
            [$status] = self::readHttpResponse($stream);
            if ($status !== 200) {
                fclose($stream);

                throw new RuntimeException("Proxy refused the connection to $host (HTTP $status)");
            }
        }

        if ($secure && @stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
            $error = openssl_error_string() ?: 'connection closed';
            fclose($stream);

            throw new RuntimeException("TLS connection to $host failed: $error");
        }

        return $stream;
    }

    /**
     * @return array{address: string, auth: string}|null
     */
    private static function proxyFor(string $host, bool $secure): ?array
    {
        $proxy = $secure ? Proxy::https() : Proxy::http();
        if ($proxy === '' || Utils::isHostInNoProxy($host, Proxy::ignore())) {
            return null;
        }

        $parts = parse_url(str_contains($proxy, '://') ? $proxy : "http://$proxy");
        if (empty($parts['host'])) {
            throw new RuntimeException('Invalid proxy setting');
        }

        $auth = isset($parts['user'])
            ? 'Proxy-Authorization: Basic ' . base64_encode(urldecode($parts['user']) . ':' . urldecode($parts['pass'] ?? '')) . "\r\n"
            : '';

        return ['address' => 'tcp://' . $parts['host'] . ':' . ($parts['port'] ?? 80), 'auth' => $auth];
    }

    /**
     * @param  resource  $stream
     * @return array{int, array<string, string>} status and headers
     */
    private static function readHttpResponse($stream): array
    {
        $status = preg_match('#^HTTP/\d\.\d (\d{3})#', (string) fgets($stream, 8192), $matches) ? (int) $matches[1] : 0;

        $headers = [];
        while (is_string($line = fgets($stream, 8192)) && trim($line) !== '') {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];
            $headers[strtolower(trim($name))] = trim($value);
        }

        return [$status, $headers];
    }
}
