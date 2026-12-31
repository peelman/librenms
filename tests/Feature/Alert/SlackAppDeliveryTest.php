<?php

declare(strict_types=1);

/**
 * SlackAppDeliveryTest.php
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

use App\Models\AlertFault;
use App\Models\AlertTransportMessage;
use App\Models\Device;
use LibreNMS\Alert\AlertData;
use LibreNMS\Alert\Transport\Slack;
use LibreNMS\Enum\AlertState;
use LibreNMS\Exceptions\AlertTransportDeliveryException;
use PHPUnit\Framework\Attributes\TestWith;

final class SlackAppDeliveryTest extends SlackAppTestCase
{
    public function testNewAlertIsPostedWithButtonsAndTracked(): void
    {
        $fault = $this->fault();

        $this->deliver(AlertState::ACTIVE);

        $post = $this->sent('chat.postMessage')->sole();
        $this->assertSame('alerts', $post['channel']);
        $this->assertSame('Something is down', $post['attachments'][0]['text']);
        $this->assertSame(['librenms_ack', 'librenms_note'], $this->buttons($post));

        $message = AlertTransportMessage::query()->where('alert_id', $this->alert->id)->sole();
        $this->assertSame(['C1', '1', [$fault->id]], [$message->channel, $message->message_id, $message->open_faults]);
    }

    public function testButtonsAreLeftOutWithoutAppToken(): void
    {
        $this->fault();
        $this->transport->transport_config = [...$this->transport->transport_config, 'slack-app-token' => null];

        $this->deliver(AlertState::ACTIVE);

        $this->assertSame([], $this->buttons($this->sent('chat.postMessage')->sole()));
    }

    /**
     * @param  list<string>  $buttons
     */
    #[TestWith([AlertState::ACTIVE, 'Something is down', true, ['librenms_ack', 'librenms_note']])]
    #[TestWith([AlertState::WORSE, 'Something is down', true, ['librenms_ack', 'librenms_note']])]
    #[TestWith([AlertState::ACKNOWLEDGED, 'Old text', false, ['librenms_unack', 'librenms_note']])]
    public function testLaterNotificationUpdatesTheMessageAndRepliesToIt(int $state, string $text, bool $broadcast, array $buttons): void
    {
        $this->postedMessage([$this->fault()], '5');

        $this->deliver($state);

        $update = $this->sent('chat.update')->sole();
        $this->assertSame(['C1', '5'], [$update['channel'], $update['ts']]);
        $this->assertSame($text, $update['attachments'][0]['text']);
        $this->assertSame($buttons, $this->buttons($update));

        $reply = $this->sent('chat.postMessage')->sole();
        $this->assertSame(['C1', '5', $broadcast], [$reply['channel'], $reply['thread_ts'], $reply['reply_broadcast']]);
        $this->assertSame('Something is down', $reply['attachments'][0]['text']);
        $this->assertSame([], $this->buttons($reply));
    }

    public function testRecoveryRemovesTheButtonsAndEndsTracking(): void
    {
        $fault = $this->fault(AlertState::RECOVERED);
        $message = $this->postedMessage([$fault], '5');

        // grouped recoveries carry the fault of the recovery log entry
        $this->deliver(AlertState::RECOVERED, $fault);

        $this->assertSame([], $this->buttons($this->sent('chat.update')->sole()));
        $this->assertSame('5', $this->sent('chat.postMessage')->sole()['thread_ts']);
        $this->assertModelMissing($message);
    }

    public function testRecoveryOfOneFaultLeavesTheGroupedMessageOpen(): void
    {
        $recovered = $this->fault(AlertState::RECOVERED);
        $message = $this->postedMessage([$recovered, $this->fault()], '5');

        $this->deliver(AlertState::RECOVERED, $recovered);

        $this->assertCount(0, $this->sent('chat.update'));
        $this->assertArrayNotHasKey('thread_ts', $this->sent('chat.postMessage')->sole());
        $this->assertModelExists($message);
    }

    public function testAcknowledgementMadeInSlackIsNotAnnouncedAgain(): void
    {
        $message = $this->postedMessage([$this->fault(AlertState::ACKNOWLEDGED)], '5', state: AlertState::ACKNOWLEDGED);
        $message->update(['content' => [...$message->content, 'status' => 'Acknowledged by oncall']]);

        $this->deliver(AlertState::ACKNOWLEDGED);

        $this->assertStringContainsString('Acknowledged by oncall', (string) json_encode($this->sent('chat.update')->sole()));
        $this->assertCount(0, $this->sent('chat.postMessage'));
    }

    public function testAcknowledgementOnlyUpdatesMessagesOfAcknowledgedFaults(): void
    {
        $acknowledged = $this->fault(AlertState::ACKNOWLEDGED);
        $firing = $this->fault();
        $this->postedMessage([$acknowledged], '5', $acknowledged);
        $this->postedMessage([$firing], '6', $firing);

        $this->deliver(AlertState::ACKNOWLEDGED);

        $this->assertSame(['5'], $this->sent('chat.update')->pluck('ts')->all());
    }

    public function testMessageOfAnEarlierIncidentIsNotReused(): void
    {
        $closed = $this->fault(AlertState::RECOVERED);
        $closed->update(['open' => 0]);
        $old = $this->postedMessage([$closed], '5');
        $this->fault();

        $this->deliver(AlertState::ACTIVE);

        $this->assertCount(0, $this->sent('chat.update'));
        $this->assertArrayNotHasKey('thread_ts', $this->sent('chat.postMessage')->sole());
        $this->assertModelMissing($old);
    }

    public function testNewMessageIsPostedIfTheOldOneWasDeletedInSlack(): void
    {
        $old = $this->postedMessage([$this->fault()], '5');
        $this->slackAnswers['chat.update'] = ['ok' => false, 'error' => 'message_not_found'];

        $this->deliver(AlertState::ACTIVE);

        $this->assertArrayNotHasKey('thread_ts', $this->sent('chat.postMessage')->sole());
        $this->assertModelMissing($old);
        $this->assertSame('1', AlertTransportMessage::query()->where('alert_id', $this->alert->id)->sole()->message_id);
    }

    public function testSlackErrorIsReportedWithoutTokens(): void
    {
        $this->fault();
        $this->slackAnswers['chat.postMessage'] = ['ok' => false, 'error' => 'not_in_channel'];

        try {
            $this->deliver(AlertState::ACTIVE);
            $this->fail('No delivery error');
        } catch (AlertTransportDeliveryException $e) {
            $this->assertStringContainsString('chat.postMessage: not_in_channel', $e->getMessage());
            $this->assertStringNotContainsString('xoxb-', $e->getMessage());
        }
    }

    public function testTransportTestOffersATestButton(): void
    {
        new Slack($this->transport)->deliver(AlertData::testData(Device::factory()->make()));

        $this->assertSame(['librenms_test'], $this->buttons($this->sent('chat.postMessage')->sole()));
    }

    private function deliver(int $state, ?AlertFault $fault = null): void
    {
        new Slack($this->transport)->deliver(new AlertData([
            'alert_id' => $this->alert->id,
            'rule_id' => $this->alert->rule_id,
            'device_id' => $this->alert->device_id,
            'fault_id' => $fault?->id,
            'state' => $state,
            'title' => 'Alert title',
            'msg' => 'Something is <b>down</b>',
        ]));
    }
}
