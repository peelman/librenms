<?php

/**
 * SlackInteractionHandler.php
 *
 * Handles button clicks and dialogs of the Slack app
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

use App\Actions\Alerts\AcknowledgeFaults;
use App\Facades\LibrenmsConfig;
use App\Models\Alert;
use App\Models\AlertFault;
use App\Models\AlertTransportMessage;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\AlertState;
use LibreNMS\Util\Http;

class SlackInteractionHandler
{
    private readonly SlackUserResolver $users;

    public function __construct(private readonly SlackApi $api, private readonly AcknowledgeFaults $acknowledgeFaults = new AcknowledgeFaults)
    {
        $this->users = new SlackUserResolver($api);
    }

    /**
     * @param  array<string, mixed>  $payload  interactive payload from Slack
     */
    public function handle(array $payload): void
    {
        $responseUrl = $payload['response_url'] ?? null;

        try {
            if ($payload['type'] === 'block_actions') {
                $this->buttonClicked($payload);
            } elseif ($payload['type'] === 'view_submission') {
                $metadata = json_decode((string) $payload['view']['private_metadata'], true);
                $responseUrl = $metadata['response_url'] ?? null;
                $this->dialogSubmitted($payload, $metadata);
            }
        } catch (SlackActionException $e) {
            $this->respond($responseUrl, $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Slack action failed: ' . $e->getMessage(), ['exception' => $e]);
            $this->respond($responseUrl, __('LibreNMS could not do this. Check the LibreNMS log for details.'));
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function buttonClicked(array $payload): void
    {
        $button = $payload['actions'][0];
        $action = $button['action_id'];

        if ($action === SlackAlertMessage::ACTION_TEST) {
            $user = $this->users->resolve($payload['user']['id']);
            $this->respond($payload['response_url'] ?? null, __('Buttons work. You are LibreNMS user :username.', ['username' => $user->username]));

            return;
        }

        if (! in_array($action, [SlackAlertMessage::ACTION_ACK, SlackAlertMessage::ACTION_UNACK, SlackAlertMessage::ACTION_NOTE], true)) {
            return;
        }

        $user = $this->users->resolve($payload['user']['id']);
        [$alert, $faults] = $this->authorizedTarget($user, $button['value']);
        $channel = $payload['container']['channel_id'];
        $messageId = $payload['container']['message_ts'];

        if ($action === SlackAlertMessage::ACTION_UNACK) {
            $this->acknowledge($alert, $faults, false, $user, '', false, $channel, $messageId);

            return;
        }

        $this->api->call('views.open', [
            'trigger_id' => $payload['trigger_id'],
            'view' => SlackAlertMessage::dialog($action, [
                'target' => $button['value'],
                'channel' => $channel,
                'message_id' => $messageId,
                'response_url' => $payload['response_url'] ?? null,
            ]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{target: string, channel: string, message_id: string}  $metadata
     */
    private function dialogSubmitted(array $payload, array $metadata): void
    {
        $user = $this->users->resolve($payload['user']['id']);
        [$alert, $faults] = $this->authorizedTarget($user, $metadata['target']);
        $values = $payload['view']['state']['values'];
        $note = trim(strip_tags((string) ($values['note']['note']['value'] ?? '')));

        if ($payload['view']['callback_id'] === SlackAlertMessage::ACTION_ACK) {
            $untilClear = ! empty($values['until_clear']['until_clear']['selected_options']);
            $this->acknowledge($alert, $faults, true, $user, $note, $untilClear, $metadata['channel'], $metadata['message_id']);
        } elseif ($payload['view']['callback_id'] === SlackAlertMessage::ACTION_NOTE && $note !== '') {
            $this->addNote($faults, $user, $note, $metadata['channel'], $metadata['message_id']);
        }
    }

    /**
     * @return array{Alert, Collection<int, AlertFault>} the alert and its firing faults the message is about
     */
    private function authorizedTarget(User $user, string $target): array
    {
        [$alertId, $faultId] = explode(':', $target) + [1 => null];

        $alert = Alert::query()->find((int) $alertId);
        if ($alert === null) {
            throw new SlackActionException(__('This alert is no longer open.'));
        }

        if ($user->cannot('update', $alert)) {
            throw new SlackActionException(__('LibreNMS user :username may not update this alert.', ['username' => $user->username]));
        }

        $faults = AlertFault::query()->open()
            ->where('rule_id', $alert->rule_id)
            ->where('device_id', $alert->device_id)
            ->where('state', '!=', AlertState::RECOVERED)
            ->when($faultId !== null, fn ($query) => $query->whereKey((int) $faultId))
            ->get();
        if ($faults->isEmpty()) {
            throw new SlackActionException(__('This alert is no longer open.'));
        }

        return [$alert, $faults];
    }

    /**
     * @param  Collection<int, AlertFault>  $faults
     */
    private function acknowledge(Alert $alert, Collection $faults, bool $acknowledge, User $user, string $note, bool $untilClear, string $channel, string $messageId): void
    {
        $targets = $faults->where('state', $acknowledge ? '!=' : '=', AlertState::ACKNOWLEDGED)->values();
        if ($targets->isEmpty()) {
            throw new SlackActionException($acknowledge ? __('This alert is already acknowledged.') : __('This alert is not acknowledged.'));
        }

        if (! $this->acknowledgeFaults->execute($targets->first(), $targets, $acknowledge, $user, $note, $untilClear)) {
            throw new \RuntimeException('The faults could not be saved');
        }

        $status = $acknowledge
            ? __('Acknowledged by :username', ['username' => SlackAlertMessage::escape($user->username)])
            : __('Unacknowledged by :username', ['username' => SlackAlertMessage::escape($user->username)]);

        $message = AlertTransportMessage::query()->postedAs($channel, $messageId)->where('alert_id', $alert->id)->first();
        if ($message?->transport !== null) {
            $message->state = $acknowledge ? AlertState::ACKNOWLEDGED : AlertState::ACTIVE;
            $message->content = [...$message->content, 'status' => $status];
            $message->save();
            new SlackAppDelivery($message->transport->transport_config, $message->transport_id)->refresh($message, $alert);
        }

        $this->reply($channel, $messageId, $status, $note);
    }

    /**
     * @param  Collection<int, AlertFault>  $faults
     */
    private function addNote(Collection $faults, User $user, string $note, string $channel, string $messageId): void
    {
        $timestamp = date(LibrenmsConfig::get('dateformat.long'));
        foreach ($faults as $fault) {
            $fault->note = trim($fault->note . PHP_EOL . "$timestamp - Note ($user->username) $note");
            $fault->save();
        }

        $this->reply($channel, $messageId, __('Note by :username', ['username' => SlackAlertMessage::escape($user->username)]), $note);
    }

    private function reply(string $channel, string $messageId, string $status, string $note): void
    {
        $this->api->call('chat.postMessage', [
            'channel' => $channel,
            'thread_ts' => $messageId,
            'text' => $note === '' ? $status : "$status:\n" . SlackAlertMessage::escape($note),
        ]);
    }

    /**
     * Tell only the user who clicked.
     */
    private function respond(?string $responseUrl, string $text): void
    {
        if ($responseUrl === null) {
            return;
        }

        try {
            Http::client()->timeout(15)->post($responseUrl, [
                'response_type' => 'ephemeral',
                'replace_original' => false,
                'text' => SlackAlertMessage::escape($text),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Could not answer the Slack user: ' . $e->getMessage());
        }
    }
}
