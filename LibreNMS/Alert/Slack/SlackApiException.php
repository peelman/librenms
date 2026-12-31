<?php

/**
 * SlackApiException.php
 *
 * Slack answered a Web API call with an error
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

class SlackApiException extends \RuntimeException
{
    /** Errors after which a posted message can never be updated again */
    private const MESSAGE_GONE = ['message_not_found', 'cant_update_message', 'edit_window_closed', 'channel_not_found', 'thread_not_found'];

    public function __construct(public readonly string $method, public readonly string $error, public readonly int $status)
    {
        parent::__construct("$method: $error", $status);
    }

    public function isMessageGone(): bool
    {
        return in_array($this->error, self::MESSAGE_GONE, true);
    }
}
