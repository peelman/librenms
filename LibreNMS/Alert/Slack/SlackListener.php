<?php

/**
 * SlackListener.php
 *
 * Receives Slack interactions over outbound Socket Mode connections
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

namespace LibreNMS\Alert\Slack;

use App\Models\AlertTransport;
use Illuminate\Support\Facades\Facade;
use LibreNMS\Alert\Transport\Slack;
use LibreNMS\Util\WebSocket;
use Psr\Log\LoggerInterface;
use Spatie\Permission\PermissionRegistrar;

class SlackListener
{
    private const RELOAD_SECONDS = 60;
    private const PING_SECONDS = 30;
    private const DEAD_SECONDS = 90;
    private const MAX_RETRY_SECONDS = 300;

    /** @var array<string, string> bot tokens by app token */
    private array $apps = [];
    /** @var array<string, WebSocket> connections by app token */
    private array $connections = [];
    /** @var array<string, array{at: float, delay: int}> when to connect again, by app token */
    private array $retries = [];
    private float $reloadAt = 0;
    private float $pingAt = 0;
    private bool $stop = false;

    public function __construct(private readonly LoggerInterface $log)
    {
    }

    public function stop(): void
    {
        $this->stop = true;
    }

    /**
     * Run until stopped.
     *
     * @param  callable(): bool  $shouldExit  checked about once a minute
     */
    public function run(callable $shouldExit): void
    {
        while (! $this->stop) {
            $now = microtime(true);
            if ($now >= $this->reloadAt) {
                if ($shouldExit()) {
                    break;
                }
                $this->reloadAt = $now + self::RELOAD_SECONDS;
                $this->loadApps();
            }

            $this->connectApps();
            $this->keepAlive();
            $this->waitForMessages();
        }

        foreach ($this->connections as $connection) {
            $connection->close();
        }
    }

    private function loadApps(): void
    {
        $apps = [];
        foreach (AlertTransport::query()->where('transport_type', 'slack')->get() as $transport) {
            $config = (array) $transport->transport_config;
            if (Slack::isAppConfig($config) && ! empty($config['slack-app-token']) && ! empty($config['slack-bot-token'])) {
                $apps[$config['slack-app-token']] = $config['slack-bot-token'];
            }
        }

        if ($apps === [] && ($this->apps !== [] || $this->pingAt === 0.0)) {
            $this->log->warning('No Slack transport has an app token, nothing to listen for');
        }

        foreach (array_diff_key($this->connections, $apps) as $appToken => $connection) {
            $connection->close();
            unset($this->connections[$appToken], $this->retries[$appToken]);
        }

        $this->apps = $apps;
    }

    private function connectApps(): void
    {
        foreach (array_keys($this->apps) as $appToken) {
            $retry = $this->retries[$appToken] ?? ['at' => 0, 'delay' => 1];
            if (isset($this->connections[$appToken]) || microtime(true) < $retry['at']) {
                continue;
            }

            $this->retries[$appToken] = [
                'at' => microtime(true) + $retry['delay'],
                'delay' => min($retry['delay'] * 2, self::MAX_RETRY_SECONDS),
            ];

            try {
                $this->connections[$appToken] = $this->connect($appToken);
            } catch (\Exception $e) {
                $this->log->error("Could not connect to Slack, next try in {$retry['delay']} seconds: " . $e->getMessage());
            }
        }
    }

    private function connect(string $appToken): WebSocket
    {
        return WebSocket::connect(new SlackApi($appToken)->callForm('apps.connections.open')['url']);
    }

    private function keepAlive(): void
    {
        $ping = microtime(true) >= $this->pingAt;
        if ($ping) {
            $this->pingAt = microtime(true) + self::PING_SECONDS;
        }

        foreach ($this->connections as $appToken => $connection) {
            if ($connection->isOpen() && $connection->secondsSinceReceived() > self::DEAD_SECONDS) {
                $connection->close();
            } elseif ($ping) {
                $connection->ping();
            }

            if (! $connection->isOpen()) {
                $this->log->notice('Slack connection lost');
                unset($this->connections[$appToken]);
            }
        }
    }

    private function waitForMessages(): void
    {
        $read = array_map(fn (WebSocket $connection) => $connection->stream(), $this->connections);
        if ($read === []) {
            sleep(1);

            return;
        }

        $write = $except = null;
        if (! @stream_select($read, $write, $except, 1)) {
            return; // nothing arrived, or a signal interrupted the wait
        }

        foreach (array_keys($read) as $appToken) {
            $connection = $this->connections[$appToken];
            foreach ($connection->receive() as $message) {
                $this->received($appToken, $connection, (array) json_decode($message, true));
            }

            if (! $connection->isOpen() && ($this->connections[$appToken] ?? null) === $connection) {
                $this->log->notice('Slack connection closed');
                unset($this->connections[$appToken]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $envelope
     */
    private function received(string $appToken, WebSocket $connection, array $envelope): void
    {
        $type = $envelope['type'] ?? '';

        if ($type === 'hello') {
            $this->log->info('Connected to Slack');
            $this->retries[$appToken]['delay'] = 1;
        } elseif ($type === 'disconnect') {
            $this->disconnectRequested($appToken, $connection, $envelope['reason'] ?? '');
        } elseif (isset($envelope['envelope_id'])) {
            // Slack shows an error if this takes more than 3 seconds, so acknowledge before doing the work.
            $connection->send((string) json_encode(['envelope_id' => $envelope['envelope_id']]));

            if ($type === 'interactive') {
                $this->log->debug('Handling Slack ' . ($envelope['payload']['type'] ?? 'interaction'));
                $this->forgetCachedState();
                new SlackInteractionHandler(new SlackApi($this->apps[$appToken]))->handle($envelope['payload']);
            }
        }
    }

    /**
     * Slack replaces connections every few hours. Open the new one before closing the old one.
     */
    private function disconnectRequested(string $appToken, WebSocket $connection, string $reason): void
    {
        unset($this->connections[$appToken]);

        if ($reason === 'link_disabled') {
            $this->log->error('Socket Mode is turned off in the settings of the Slack app');
            $this->retries[$appToken] = ['at' => microtime(true) + self::MAX_RETRY_SECONDS, 'delay' => self::MAX_RETRY_SECONDS];
        } else {
            $this->log->debug("Slack asked to reconnect: $reason");
            $this->connectApps();
        }

        $connection->close();
    }

    /**
     * Permissions can change while the listener runs.
     */
    private function forgetCachedState(): void
    {
        app()->forgetScopedInstances();
        Facade::clearResolvedInstances();
        app(PermissionRegistrar::class)->clearPermissionsCollection();
    }
}
