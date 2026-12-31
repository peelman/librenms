<?php

declare(strict_types=1);

/**
 * SlackAppTestCase.php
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

namespace LibreNMS\Tests\Feature\Alert;

use App\Models\Alert;
use App\Models\AlertFault;
use App\Models\AlertRule;
use App\Models\AlertTransport;
use App\Models\AlertTransportMessage;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use LibreNMS\Enum\AlertState;
use LibreNMS\Tests\TestCase;
use Spatie\Permission\Models\Role;

abstract class SlackAppTestCase extends TestCase
{
    use DatabaseTransactions;

    protected AlertTransport $transport;
    protected Alert $alert;
    /** @var array<string, array<string, mixed>> Slack answers by method, that replace the default ones */
    protected array $slackAnswers = [];
    /** @var array<string, mixed> */
    protected array $slackUser = ['id' => 'U1', 'team_id' => 'T1', 'profile' => ['email' => 'oncall@example.com']];
    private int $posted = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake([
            'hooks.slack.com/*' => Http::response('ok'),
            'slack.com/api/*' => function (Request $request) {
                $method = basename($request->url());

                return Http::response($this->slackAnswers[$method] ?? match ($method) {
                    'chat.postMessage' => ['ok' => true, 'channel' => 'C1', 'ts' => (string) ++$this->posted],
                    'users.info' => ['ok' => true, 'user' => $this->slackUser],
                    'auth.test' => ['ok' => true, 'team_id' => 'T1', 'enterprise_id' => null],
                    default => ['ok' => true],
                });
            },
        ]);

        $this->transport = AlertTransport::factory()->create([
            'transport_type' => 'slack',
            'transport_config' => [
                'slack-type' => 'app',
                'slack-bot-token' => 'xoxb-bot',
                'slack-app-token' => 'xapp-app',
                'slack-channel' => 'alerts',
            ],
        ]);

        $device = Device::factory()->create();
        $rule = AlertRule::factory()->create();
        $this->alert = Alert::factory()->create([
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
            'open' => 1,
            'alerted' => 1,
            'info' => [],
        ]);
    }

    protected function fault(int $state = AlertState::ACTIVE): AlertFault
    {
        return AlertFault::create([
            'rule_id' => $this->alert->rule_id,
            'device_id' => $this->alert->device_id,
            'entity_key' => uniqid(),
            'state' => $state,
            'open' => 1,
            'alerted' => 1,
            'details' => ['rule' => []],
        ]);
    }

    /**
     * @param  list<AlertFault>  $openFaults
     */
    protected function postedMessage(array $openFaults, string $messageId, ?AlertFault $fault = null, int $state = AlertState::ACTIVE): AlertTransportMessage
    {
        return AlertTransportMessage::create([
            'transport_id' => $this->transport->transport_id,
            'alert_id' => $this->alert->id,
            'fault_id' => $fault?->id,
            'open_faults' => array_column($openFaults, 'id'),
            'channel' => 'C1',
            'message_id' => $messageId,
            'state' => $state,
            'content' => ['title' => 'Old title', 'text' => 'Old text'],
        ]);
    }

    protected function admin(string $email = 'oncall@example.com'): User
    {
        Role::findOrCreate('admin');
        $user = User::factory()->create(['enabled' => 1, 'email' => $email, 'username' => 'oncall']);
        $user->assignRole('admin');

        return $user;
    }

    /**
     * @return Collection<int, array<mixed>> bodies of the requests to a Slack method
     */
    protected function sent(string $method): Collection
    {
        return Http::recorded(fn (Request $request): bool => $request->url() === "https://slack.com/api/$method")
            ->map(fn (array $pair): array => $pair[0]->data())->values();
    }

    /**
     * @param  array<mixed>  $message
     * @return list<string> action ids of the buttons in a message
     */
    protected function buttons(array $message): array
    {
        return array_values(array_filter(Arr::flatten(data_get($message, 'attachments.*.blocks.*.elements.*.action_id'))));
    }
}
