<?php

declare(strict_types=1);

/**
 * SlackInteractionHandlerTest.php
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

use App\Models\Eventlog;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LibreNMS\Alert\Slack\SlackApi;
use LibreNMS\Alert\Slack\SlackInteractionHandler;
use LibreNMS\Enum\AlertState;
use PHPUnit\Framework\Attributes\DataProvider;

final class SlackInteractionHandlerTest extends SlackAppTestCase
{
    private const RESPONSE_URL = 'https://hooks.slack.com/actions/1';

    public function testAcknowledgeButtonOpensTheDialog(): void
    {
        $this->admin();
        $this->fault();

        $this->click('librenms_ack', (string) $this->alert->id);

        $dialog = $this->sent('views.open')->sole();
        $this->assertSame('trigger', $dialog['trigger_id']);
        $this->assertSame('librenms_ack', $dialog['view']['callback_id']);
        $this->assertNull($this->ephemeral());
    }

    public function testAcknowledgeDialogAcknowledgesAllFaultsOfTheMessage(): void
    {
        $this->admin();
        $faults = [$this->fault(), $this->fault()];
        $this->postedMessage($faults, '5');

        $this->submit('librenms_ack', (string) $this->alert->id, 'On <b>it</b>', untilClear: true);

        foreach ($faults as $fault) {
            $fault->refresh();
            $this->assertSame(AlertState::ACKNOWLEDGED, $fault->state);
            $this->assertTrue($fault->info['until_clear']);
            $this->assertStringContainsString('Ack (oncall) On it', (string) $fault->note);
        }
        $this->assertSame(AlertState::ACKNOWLEDGED, $this->alert->refresh()->state);
        $this->assertSame(['librenms_unack', 'librenms_note'], $this->buttons($this->sent('chat.update')->sole()));
        $reply = $this->sent('chat.postMessage')->sole();
        $this->assertSame('5', $reply['thread_ts']);
        $this->assertSame("Acknowledged by oncall:\nOn it", $reply['text']);
        $this->assertTrue(Eventlog::query()->where('device_id', $this->alert->device_id)->where('message', 'like', 'oncall acknowledged alert%')->exists());
    }

    public function testDialogOfASingleFaultLeavesOtherFaultsAlone(): void
    {
        $this->admin();
        $fault = $this->fault();
        $other = $this->fault();
        $this->postedMessage([$fault], '5', $fault);

        $this->submit('librenms_ack', "{$this->alert->id}:$fault->id");

        $this->assertSame(AlertState::ACKNOWLEDGED, $fault->refresh()->state);
        $this->assertSame(AlertState::ACTIVE, $other->refresh()->state);
    }

    public function testUnacknowledgeButtonWorksWithoutDialog(): void
    {
        $this->admin();
        $fault = $this->fault(AlertState::ACKNOWLEDGED);
        $this->postedMessage([$fault], '5', state: AlertState::ACKNOWLEDGED);

        $this->click('librenms_unack', (string) $this->alert->id);

        $this->assertSame(AlertState::ACTIVE, $fault->refresh()->state);
        $this->assertSame(['librenms_ack', 'librenms_note'], $this->buttons($this->sent('chat.update')->sole()));
        $this->assertCount(0, $this->sent('views.open'));
    }

    public function testNoteIsAddedToTheExistingNotes(): void
    {
        $this->admin();
        $fault = $this->fault();
        $fault->update(['note' => 'First note']);

        $this->submit('librenms_note', (string) $this->alert->id, 'Called the ISP & waiting');

        $this->assertStringStartsWith('First note', (string) $fault->refresh()->note);
        $this->assertStringContainsString('Note (oncall) Called the ISP & waiting', (string) $fault->note);
        $this->assertSame(AlertState::ACTIVE, $fault->state);
        $this->assertSame("Note by oncall:\nCalled the ISP &amp; waiting", $this->sent('chat.postMessage')->sole()['text']);
    }

    public function testClosedAlertIsNotChanged(): void
    {
        $this->admin();
        $fault = $this->fault(AlertState::RECOVERED);

        $this->submit('librenms_ack', (string) $this->alert->id);

        $this->assertSame(AlertState::RECOVERED, $fault->refresh()->state);
        $this->assertSame('This alert is no longer open.', $this->ephemeral());
    }

    /**
     * @param  array<string, mixed>  $slackUser
     * @param  list<array<string, mixed>>  $users
     */
    #[DataProvider('unauthorizedUsers')]
    public function testUserWhoMayNotUpdateTheAlertIsRefused(array $slackUser, array $users, string $reason): void
    {
        foreach ($users as $user) {
            User::factory()->create(['username' => 'reader', 'enabled' => 1, 'email' => 'oncall@example.com', ...$user]);
        }
        if ($users === []) {
            $this->admin(); // would be allowed if the Slack user were matched to it
        }
        $this->slackUser = array_replace($this->slackUser, $slackUser);
        $fault = $this->fault(AlertState::ACKNOWLEDGED);

        $this->click('librenms_unack', (string) $this->alert->id);
        $this->submit('librenms_note', (string) $this->alert->id, 'Not allowed');

        $this->assertSame(AlertState::ACKNOWLEDGED, $fault->refresh()->state);
        $this->assertSame('', (string) $fault->note);
        $this->assertStringContainsString($reason, (string) $this->ephemeral());
    }

    /**
     * @return array<string, array{array<string, mixed>, list<array<string, mixed>>, string}>
     */
    public static function unauthorizedUsers(): array
    {
        return [
            'no permission' => [[], [[]], 'may not update'],
            'other organization with the same email' => [['team_id' => 'T2'], [], 'cannot see an email address'],
            'no email scope' => [['profile' => []], [], 'cannot see an email address'],
            'unknown email' => [['profile' => ['email' => 'nobody@example.com']], [], 'No LibreNMS user'],
            'disabled user' => [[], [['enabled' => 0]], 'No LibreNMS user'],
            'ambiguous email' => [[], [[], ['username' => 'reader2']], 'More than one LibreNMS user'],
        ];
    }

    public function testTestButtonNamesTheLinkedUser(): void
    {
        $this->admin();

        $this->click('librenms_test', 'test');

        $this->assertSame('Buttons work. You are LibreNMS user oncall.', $this->ephemeral());
    }

    private function click(string $action, string $target): void
    {
        $this->handle([
            'type' => 'block_actions',
            'user' => ['id' => 'U1'],
            'trigger_id' => 'trigger',
            'response_url' => self::RESPONSE_URL,
            'container' => ['channel_id' => 'C1', 'message_ts' => '5'],
            'actions' => [['action_id' => $action, 'value' => $target]],
        ]);
    }

    private function submit(string $action, string $target, string $note = '', bool $untilClear = false): void
    {
        $this->handle([
            'type' => 'view_submission',
            'user' => ['id' => 'U1'],
            'view' => [
                'callback_id' => $action,
                'private_metadata' => json_encode(['target' => $target, 'channel' => 'C1', 'message_id' => '5', 'response_url' => self::RESPONSE_URL]),
                'state' => ['values' => [
                    'note' => ['note' => ['value' => $note]],
                    'until_clear' => ['until_clear' => ['selected_options' => $untilClear ? [['value' => '1']] : []]],
                ]],
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function handle(array $payload): void
    {
        new SlackInteractionHandler(new SlackApi('xoxb-bot'))->handle($payload);
    }

    private function ephemeral(): ?string
    {
        $sent = Http::recorded(fn (Request $request): bool => $request->url() === self::RESPONSE_URL)->last();

        return $sent === null ? null : $sent[0]->data()['text'];
    }
}
