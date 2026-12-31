<?php

/**
 * SlackApi.php
 *
 * Client for the Slack Web API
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

use Illuminate\Http\Client\Response;
use LibreNMS\Util\Http;

class SlackApi
{
    private const BASE_URL = 'https://slack.com/api/';

    public function __construct(private readonly string $token)
    {
    }

    public function tokenHash(): string
    {
        return hash('xxh128', $this->token);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     *
     * @throws SlackApiException
     */
    public function call(string $method, array $params = []): array
    {
        return $this->result($method, Http::client()->timeout(15)->withToken($this->token)
            ->withBody((string) json_encode($params), 'application/json; charset=utf-8')
            ->post(self::BASE_URL . $method));
    }

    /**
     * Some methods, such as users.info, do not accept JSON.
     *
     * @param  array<string, string>  $params
     * @return array<string, mixed>
     *
     * @throws SlackApiException
     */
    public function callForm(string $method, array $params = []): array
    {
        return $this->result($method, Http::client()->timeout(15)->withToken($this->token)->asForm()
            ->post(self::BASE_URL . $method, $params));
    }

    /**
     * @return array<string, mixed>
     */
    private function result(string $method, Response $response): array
    {
        if ($response->json('ok') !== true) {
            throw new SlackApiException($method, (string) $response->json('error', 'unexpected response'), $response->status());
        }

        return $response->json();
    }
}
