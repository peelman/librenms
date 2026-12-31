<?php

/**
 * SlackAppDelivery.php
 *
 * Posts alerts as a Slack app and keeps one message per open alert up to date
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

use App\Models\Alert;
use App\Models\AlertFault;
use App\Models\AlertTransportMessage;
use Illuminate\Support\Collection;
use LibreNMS\Alert\AlertData;
use LibreNMS\Alert\Transport\Slack;
use LibreNMS\Enum\AlertState;
use LibreNMS\Exceptions\AlertTransportDeliveryException;

class SlackAppDelivery
{
    private readonly SlackApi $api;

    /**
     * @param  array<string, mixed>  $config  config of the Slack transport
     */
    public function __construct(private readonly array $config, private readonly ?int $transportId)
    {
        $this->api = new SlackApi((string) ($config['slack-bot-token'] ?? ''));
    }

    /**
     * @throws AlertTransportDeliveryException
     */
    public function deliver(AlertData $data, string $text): bool
    {
        $alert = $data->alert_id ? Alert::query()->find($data->alert_id) : null;

        try {
            if ($this->transportId === null || $alert === null) {
                $this->postUntracked($data, $text, isTest: ! $data->alert_id);

                return true;
            }

            $updated = false;
            foreach ($this->openMessages($data, $alert) as $message) {
                $updated = $this->updateThread($message, $alert, $data, $text) || $updated;
            }

            if (! $updated) {
                $data->state === AlertState::RECOVERED
                    ? $this->postUntracked($data, $text)
                    : $this->postTracked($alert, $data, $text);
            }

            return true;
        } catch (SlackApiException $e) {
            throw new AlertTransportDeliveryException($data, $e->status, $e->getMessage(), $text, ['channel' => $this->config['slack-channel'] ?? null]);
        }
    }

    /**
     * Send the current content of a message to Slack.
     *
     * @throws SlackApiException
     */
    public function refresh(AlertTransportMessage $message, Alert $alert): void
    {
        $this->api->call('chat.update', [
            'channel' => $message->channel,
            'ts' => $message->message_id,
            'attachments' => SlackAlertMessage::tracked($message, $alert, $this->author(), $this->isInteractive()),
        ]);
    }

    /**
     * Messages of the current incident that this notification is about.
     *
     * @return Collection<int, AlertTransportMessage>
     */
    private function openMessages(AlertData $data, Alert $alert): Collection
    {
        $openFaults = AlertFault::query()->open()->where('rule_id', $alert->rule_id)->where('device_id', $alert->device_id)->get()->keyBy('id');

        // The alert id is reused, so a message whose faults are all closed is from an earlier incident.
        [$messages, $stale] = AlertTransportMessage::query()
            ->where('transport_id', $this->transportId)
            ->where('alert_id', $alert->id)
            ->get()
            ->partition(fn (AlertTransportMessage $message): bool => $openFaults->hasAny($message->open_faults));
        AlertTransportMessage::query()->whereKey($stale->modelKeys())->delete();

        $exact = $messages->where('fault_id', $data->fault_id);
        $grouped = $messages->whereNull('fault_id');

        if ($data->state === AlertState::ACKNOWLEDGED && $data->fault_id === null) {
            // One acknowledgement is sent for the rule and device, even if each fault has its own message.
            return $messages->filter(fn (AlertTransportMessage $message): bool => $message->fault_id === null
                || (int) $openFaults->get($message->fault_id)?->state === AlertState::ACKNOWLEDGED);
        }

        if ($data->state === AlertState::RECOVERED && $exact->isEmpty()) {
            // The grouped message has only recovered when none of its faults are left.
            return $openFaults->where('state', '!=', AlertState::RECOVERED)->isEmpty() ? $grouped : $grouped->take(0);
        }

        if ($data->fault_id === null) {
            // The faults are now reported together, stop updating their own messages.
            AlertTransportMessage::query()->whereKey($messages->whereNotNull('fault_id')->modelKeys())->delete();
        }

        return $exact;
    }

    /**
     * Update a message and reply to it, so that the update is noticed.
     *
     * @return bool false if the message no longer exists in Slack
     */
    private function updateThread(AlertTransportMessage $message, Alert $alert, AlertData $data, string $text): bool
    {
        $wasAcknowledged = $message->state === AlertState::ACKNOWLEDGED;
        $isAcknowledged = $data->state === AlertState::ACKNOWLEDGED;

        $message->state = (int) $data->state;
        $message->open_faults = $this->openFaultIds($alert, $data);
        // An acknowledged alert keeps showing the problem, the acknowledgement itself goes to the thread.
        $message->content = $isAcknowledged
            ? [...$message->content, 'status' => $wasAcknowledged ? $message->content['status'] ?? null : __('Acknowledged')]
            : ['title' => $data->title, 'text' => $text];

        try {
            $this->refresh($message, $alert);
        } catch (SlackApiException $e) {
            if ($e->isMessageGone()) {
                $message->delete();

                return false;
            }

            throw $e;
        }

        // An acknowledgement made in Slack was already announced in the thread.
        if (! ($wasAcknowledged && $isAcknowledged)) {
            $this->post([SlackAlertMessage::attachment($data->title, $text, (int) $data->state, $this->author())], [
                'thread_ts' => $message->message_id,
                'reply_broadcast' => ! $isAcknowledged,
            ], $message->channel);
        }

        $data->state === AlertState::RECOVERED ? $message->delete() : $message->save();

        return true;
    }

    private function postTracked(Alert $alert, AlertData $data, string $text): void
    {
        $message = new AlertTransportMessage([
            'transport_id' => $this->transportId,
            'alert_id' => $alert->id,
            'fault_id' => $data->fault_id,
            'open_faults' => $this->openFaultIds($alert, $data),
            'state' => (int) $data->state,
            'content' => ['title' => $data->title, 'text' => $text],
        ]);

        $posted = $this->post(SlackAlertMessage::tracked($message, $alert, $this->author(), $this->isInteractive()));

        $message->channel = $posted['channel'];
        $message->message_id = $posted['ts'];
        $message->save();
    }

    private function postUntracked(AlertData $data, string $text, bool $isTest = false): void
    {
        $attachments = [SlackAlertMessage::attachment($data->title, $text, (int) $data->state, $this->author())];
        if ($isTest && $this->isInteractive()) {
            $attachments[] = SlackAlertMessage::testActions((int) $data->state);
        }

        $this->post($attachments);
    }

    /**
     * @param  list<array<string, mixed>>  $attachments
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function post(array $attachments, array $options = [], ?string $channel = null): array
    {
        $icon = Slack::formatEmoji($this->config['slack-icon_emoji'] ?? null);

        return $this->api->call('chat.postMessage', [
            'channel' => $channel ?? $this->config['slack-channel'] ?? '',
            'attachments' => $attachments,
            ...($icon === null ? [] : ['icon_emoji' => $icon]),
            ...$options,
        ]);
    }

    /**
     * @return list<int>
     */
    private function openFaultIds(Alert $alert, AlertData $data): array
    {
        if ($data->fault_id !== null) {
            return [$data->fault_id];
        }

        return AlertFault::query()->open()
            ->where('rule_id', $alert->rule_id)
            ->where('device_id', $alert->device_id)
            ->where('state', '!=', AlertState::RECOVERED)
            ->pluck('id')->all();
    }

    private function author(): ?string
    {
        return $this->config['slack-author'] ?? null;
    }

    private function isInteractive(): bool
    {
        return ! empty($this->config['slack-app-token']);
    }
}
