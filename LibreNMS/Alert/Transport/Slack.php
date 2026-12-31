<?php

/* Copyright (C) 2014 Daniel Preussker <f0o@devilcode.org>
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
 * along with this program.  If not, see <https://www.gnu.org/licenses/>. */

/**
 * API Transport
 *
 * @author f0o <f0o@devilcode.org>
 * @copyright 2014 f0o, LibreNMS
 * @license GPL
 */

namespace LibreNMS\Alert\Transport;

use Illuminate\Support\Str;
use LibreNMS\Alert\AlertData;
use LibreNMS\Alert\Slack\SlackAppDelivery;
use LibreNMS\Alert\Transport;
use LibreNMS\Exceptions\AlertTransportDeliveryException;
use LibreNMS\Interfaces\Alert\AlertTransport;
use LibreNMS\Util\Http;

class Slack extends Transport implements AlertTransport
{
    private readonly ?int $transportId;

    public function __construct(?\App\Models\AlertTransport $transport = null)
    {
        parent::__construct($transport);
        $this->transportId = $transport?->transport_id;
    }

    public function deliver(AlertData $alert_data): bool
    {
        if (self::isAppConfig($this->config)) {
            return new SlackAppDelivery($this->config, $this->transportId)->deliver($alert_data, $this->formatMessage($alert_data));
        }

        $slack_opts = $this->parseUserOptions($this->config['slack-options'] ?? '');
        $icon = $this->config['slack-icon_emoji'] ?? $slack_opts['icon_emoji'] ?? null;
        $slack_msg = $this->formatMessage($alert_data);

        $data = [
            'attachments' => [
                0 => [
                    'fallback' => $slack_msg,
                    'color' => self::getColorForState($alert_data->state),
                    'title' => $alert_data->title ?? null,
                    'text' => $slack_msg,
                    'mrkdwn_in' => ['text', 'fallback'],
                    'author_name' => $this->config['slack-author'] ?? $slack_opts['author'] ?? null,
                ],
            ],
            'channel' => $this->config['slack-channel'] ?? $slack_opts['channel'] ?? null,
            'icon_emoji' => self::formatEmoji($icon),
        ];

        $res = Http::client()->post($this->config['slack-url'] ?? '', $data);

        if ($res->successful()) {
            return true;
        }

        throw new AlertTransportDeliveryException($alert_data, $res->status(), $res->body(), $slack_msg, $data);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function isAppConfig(array $config): bool
    {
        return ($config['slack-type'] ?? 'webhook') === 'app';
    }

    public static function formatEmoji(?string $icon): ?string
    {
        return $icon ? Str::finish(Str::start($icon, ':'), ':') : null;
    }

    private function formatMessage(AlertData $alert_data): string
    {
        $slack_msg = html_entity_decode(strip_tags($alert_data->msg ?? ''), ENT_QUOTES);

        /*
         * Normalize spaces since you might want to do logic in your template, and Slack is
         * very sensitive to spaces.  This turns every instance of two or more spaces into
         * one space.
         */
        $slack_msg = preg_replace('/ {2,}/', ' ', $slack_msg);

        /*
         * Replace "standard" markdown links with Slack-specific markdown.
         * This has to be done after strip_tags() because these are actually tags.
         * So [Target](https://mysite.example.com) becomes <https://mysite.example.com|Target>
         */
        return (string) preg_replace('/\[([^\]]+)\]\(((https?|mailto|ftp):[^\)]+)\)/', '<$2|$1>', (string) $slack_msg);
    }

    public static function configTemplate(): array
    {
        return [
            'config' => [
                [
                    'title' => 'Connection',
                    'name' => 'slack-type',
                    'descr' => 'A webhook only sends alerts. An app also updates them and lets users respond from Slack',
                    'type' => 'select',
                    'options' => [
                        'Incoming webhook' => 'webhook',
                        'Slack app' => 'app',
                    ],
                    'default' => 'webhook',
                ],
                [
                    'title' => 'Webhook URL',
                    'name' => 'slack-url',
                    'descr' => 'Slack Webhook URL',
                    'type' => 'text',
                    'visible_if' => ['slack-type' => 'webhook'],
                ],
                [
                    'title' => 'Bot Token',
                    'name' => 'slack-bot-token',
                    'descr' => 'Bot User OAuth Token, starts with xoxb-',
                    'type' => 'password',
                    'visible_if' => ['slack-type' => 'app'],
                ],
                [
                    'title' => 'App Token',
                    'name' => 'slack-app-token',
                    'descr' => 'App-level token, starts with xapp-. Leave empty to send alerts without buttons',
                    'type' => 'password',
                    'visible_if' => ['slack-type' => 'app'],
                ],
                [
                    'title' => 'Channel',
                    'name' => 'slack-channel',
                    'descr' => 'Channel to post to',
                    'type' => 'text',
                ],
                [
                    'title' => 'Author Name',
                    'name' => 'slack-author',
                    'descr' => 'Name of author',
                    'type' => 'text',
                    'default' => 'LibreNMS',
                ],
                [
                    'title' => 'Icon',
                    'name' => 'slack-icon_emoji',
                    'descr' => 'Name of emoji for icon',
                    'type' => 'text',
                ],
            ],
            'validation' => [
                'slack-type' => 'in:webhook,app',
                'slack-url' => 'required_unless:slack-type,app|url',
                'slack-bot-token' => 'required_if:slack-type,app|starts_with:xoxb-',
                'slack-app-token' => 'starts_with:xapp-',
                'slack-channel' => 'required_if:slack-type,app|string',
                'slack-author' => 'string',
                'slack-icon_emoji' => 'string',
            ],
        ];
    }
}
