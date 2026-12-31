<?php

/**
 * SlackListen.php
 *
 * Listen for Slack button clicks and dialogs, runs until stopped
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

namespace App\Console\Commands;

use App\Console\LnmsCommand;
use LibreNMS\Alert\Slack\SlackListener;
use LibreNMS\Util\Git;
use Psr\Log\LogLevel;
use Symfony\Component\Console\Logger\ConsoleLogger;
use Symfony\Component\Console\Output\OutputInterface;

class SlackListen extends LnmsCommand
{
    protected $name = 'slack:listen';

    public function handle(): int
    {
        $listener = new SlackListener(new ConsoleLogger($this->output, [
            LogLevel::NOTICE => OutputInterface::VERBOSITY_NORMAL,
            LogLevel::INFO => OutputInterface::VERBOSITY_NORMAL,
            LogLevel::DEBUG => OutputInterface::VERBOSITY_VERBOSE,
        ]));

        if (extension_loaded('pcntl')) {
            $this->trap([SIGINT, SIGTERM], fn () => $listener->stop());
        }

        // Exit after an update, so that systemd starts the new code.
        $version = (new Git)->commitHash();
        $listener->run(fn (): bool => (new Git)->commitHash() !== $version);

        return 0;
    }
}
