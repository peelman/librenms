<?php

declare(strict_types=1);

/**
 * WebSocketTest.php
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

namespace LibreNMS\Tests\Unit\Util;

use LibreNMS\Util\WebSocket;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class WebSocketTest extends TestCase
{
    /** @var resource */
    private $server;
    private WebSocket $socket;

    protected function setUp(): void
    {
        [$client, $this->server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_blocking($this->server, false);
        $this->socket = new WebSocket($client);
    }

    public function testMessageIsReturnedOnceItIsComplete(): void
    {
        fwrite($this->server, "\x81\x05he");
        $this->assertSame([], $this->socket->receive());

        fwrite($this->server, "llo\x81\x02ok");
        $this->assertSame(['hello', 'ok'], $this->socket->receive());
    }

    public function testFragmentsAreJoinedAroundControlFrames(): void
    {
        fwrite($this->server, "\x01\x03hel\x89\x01p\x80\x02lo");

        $this->assertSame(['hello'], $this->socket->receive());
        $this->assertSame([0x8A, 'p'], $this->readClientFrame());
    }

    #[TestWith([126, "\x7E\x00\x7E"])]
    #[TestWith([70000, "\x7F\x00\x00\x00\x00\x00\x01\x11\x70"])]
    public function testLongMessageIsReceived(int $length, string $lengthBytes): void
    {
        $text = str_repeat('a', $length);
        $frame = "\x81$lengthBytes$text";
        $received = [];
        foreach (str_split($frame, 8192) as $part) {
            fwrite($this->server, $part);
            $received = [...$received, ...$this->socket->receive()];
        }

        $this->assertSame([$text], $received);
    }

    #[TestWith([5])]
    #[TestWith([300])]
    public function testSentMessageIsMasked(int $length): void
    {
        $text = str_repeat('abc', $length);

        $this->socket->send($text);

        $this->assertSame([0x81, $text], $this->readClientFrame());
    }

    public function testCloseFrameIsAnsweredAndEndsTheConnection(): void
    {
        fwrite($this->server, "\x88\x02\x03\xE8");

        $this->assertSame([], $this->socket->receive());
        $this->assertFalse($this->socket->isOpen());
        $this->assertSame([0x88, "\x03\xE8"], $this->readClientFrame());
    }

    public function testDroppedConnectionIsNoticedAfterTheLastMessage(): void
    {
        fwrite($this->server, "\x81\x02ok");
        fclose($this->server);

        $this->assertSame(['ok'], $this->socket->receive());
        $this->assertFalse($this->socket->isOpen());
    }

    /**
     * @return array{int, string} first byte and unmasked payload
     */
    private function readClientFrame(): array
    {
        $first = ord((string) fread($this->server, 1));
        $length = ord((string) fread($this->server, 1));
        $this->assertSame(0x80, $length & 0x80, 'Client frames must be masked');
        $length &= 0x7F;
        if ($length === 126) {
            $length = unpack('n', (string) fread($this->server, 2))[1];
        }
        $mask = (string) fread($this->server, 4);

        return [$first, (string) fread($this->server, $length) ^ str_pad('', $length, $mask)];
    }
}
