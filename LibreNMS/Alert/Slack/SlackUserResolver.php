<?php

/**
 * SlackUserResolver.php
 *
 * Finds the LibreNMS user of a Slack user by email address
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

use App\Models\User;
use Illuminate\Support\Facades\Cache;

class SlackUserResolver
{
    private const CACHE_SECONDS = 300;

    public function __construct(private readonly SlackApi $api)
    {
    }

    /**
     * @throws SlackApiException
     * @throws SlackActionException if there is no LibreNMS user to act as
     */
    public function resolve(string $slackUserId): User
    {
        $cacheKey = "slack-user-email.{$this->api->tokenHash()}.$slackUserId";
        $email = Cache::get($cacheKey) ?? $this->email($slackUserId);
        if ($email === '') {
            throw new SlackActionException(__('LibreNMS cannot see an email address for your Slack account, so it cannot tell who you are.'));
        }
        Cache::put($cacheKey, $email, self::CACHE_SECONDS);

        $users = User::query()->where('email', $email)->where('enabled', 1)->limit(2)->get();
        if ($users->count() !== 1) {
            throw new SlackActionException($users->isEmpty()
                ? __('No LibreNMS user has the email address :email.', ['email' => $email])
                : __('More than one LibreNMS user has the email address :email.', ['email' => $email]));
        }

        return $users->sole();
    }

    private function email(string $slackUserId): string
    {
        $user = $this->api->callForm('users.info', ['user' => $slackUserId])['user'];

        // Users of other organizations can be in shared channels. Their organization controls their email address.
        $team = $this->api->callForm('auth.test');
        $sameOrganization = ($user['team_id'] ?? null) === $team['team_id']
            || (! empty($team['enterprise_id']) && ($user['enterprise_user']['enterprise_id'] ?? null) === $team['enterprise_id']);

        if (! $sameOrganization || ! empty($user['deleted']) || ! empty($user['is_bot'])) {
            return '';
        }

        return trim((string) ($user['profile']['email'] ?? ''));
    }
}
