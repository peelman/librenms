<?php

/**
 * SlackAlertMessage.php
 *
 * Builds the attachments and dialogs of the Slack app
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

use App\Facades\LibrenmsConfig;
use App\Models\Alert;
use App\Models\AlertTransportMessage;
use LibreNMS\Alert\Transport;
use LibreNMS\Enum\AlertState;

class SlackAlertMessage
{
    public const ACTION_ACK = 'librenms_ack';
    public const ACTION_UNACK = 'librenms_unack';
    public const ACTION_NOTE = 'librenms_note';
    public const ACTION_TEST = 'librenms_test';

    /**
     * @return array<string, mixed>
     */
    public static function attachment(?string $title, string $text, int $state, ?string $author, ?string $link = null): array
    {
        return [
            'fallback' => $text,
            'color' => Transport::getColorForState($state),
            'title' => $title,
            ...($link === null ? [] : ['title_link' => $link]),
            'text' => $text,
            'mrkdwn_in' => ['text', 'fallback'],
            'author_name' => $author,
        ];
    }

    /**
     * The attachments of a message that is kept up to date.
     *
     * @return list<array<string, mixed>>
     */
    public static function tracked(AlertTransportMessage $message, Alert $alert, ?string $author, bool $interactive): array
    {
        $attachments = [
            self::attachment(
                $message->content['title'],
                $message->content['text'],
                $message->state,
                $author,
                route('device.faults', ['device' => $alert->device_id])
            ),
        ];

        $blocks = [];
        if (! empty($message->content['status'])) {
            $blocks[] = ['type' => 'context', 'elements' => [['type' => 'mrkdwn', 'text' => $message->content['status']]]];
        }

        if ($interactive && $message->state !== AlertState::RECOVERED) {
            $target = $alert->id . ($message->fault_id === null ? '' : ':' . $message->fault_id);
            $blocks[] = ['type' => 'actions', 'elements' => [
                $message->state === AlertState::ACKNOWLEDGED
                    ? self::button(self::ACTION_UNACK, __('Unacknowledge'), $target)
                    : self::button(self::ACTION_ACK, __('Acknowledge'), $target, 'primary'),
                self::button(self::ACTION_NOTE, __('Add note'), $target),
            ]];
        }

        if ($blocks !== []) {
            $attachments[] = self::blockAttachment($blocks, $message->state);
        }

        return $attachments;
    }

    /**
     * @return array<string, mixed>
     */
    public static function testActions(int $state): array
    {
        return self::blockAttachment([
            ['type' => 'actions', 'elements' => [self::button(self::ACTION_TEST, __('Test buttons'), 'test')]],
        ], $state);
    }

    /**
     * @param  array<string, mixed>  $metadata  returned by Slack when the dialog is submitted
     * @return array<string, mixed>
     */
    public static function dialog(string $action, array $metadata): array
    {
        $acknowledge = $action === self::ACTION_ACK;

        $blocks = [[
            'type' => 'input',
            'block_id' => 'note',
            'optional' => $acknowledge,
            'label' => self::plain(__('Note')),
            'element' => ['type' => 'plain_text_input', 'action_id' => 'note', 'multiline' => true, 'max_length' => 2000],
        ]];

        if ($acknowledge) {
            $option = ['text' => self::plain(__('Acknowledge until alert clears')), 'value' => '1'];
            $blocks[] = [
                'type' => 'input',
                'block_id' => 'until_clear',
                'optional' => true,
                'label' => self::plain(__('Options')),
                'element' => [
                    'type' => 'checkboxes',
                    'action_id' => 'until_clear',
                    'options' => [$option],
                    ...(LibrenmsConfig::get('alert.ack_until_clear') ? ['initial_options' => [$option]] : []),
                ],
            ];
        }

        return [
            'type' => 'modal',
            'callback_id' => $action,
            'private_metadata' => json_encode($metadata),
            'title' => self::plain($acknowledge ? __('Acknowledge alert') : __('Add note')),
            'submit' => self::plain($acknowledge ? __('Acknowledge') : __('Save')),
            'close' => self::plain(__('Cancel')),
            'blocks' => $blocks,
        ];
    }

    public static function escape(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @return array<string, mixed>
     */
    private static function blockAttachment(array $blocks, int $state): array
    {
        return [
            'fallback' => __('Alert actions'),
            'color' => Transport::getColorForState($state),
            'blocks' => $blocks,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function button(string $action, string $text, string $value, ?string $style = null): array
    {
        return [
            'type' => 'button',
            'action_id' => $action,
            'text' => self::plain($text),
            'value' => $value,
            ...($style === null ? [] : ['style' => $style]),
        ];
    }

    /**
     * @return array{type: string, text: string}
     */
    private static function plain(string $text): array
    {
        return ['type' => 'plain_text', 'text' => $text];
    }
}
