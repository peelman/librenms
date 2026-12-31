<?php

namespace App\Actions\Alerts;

use App\Facades\LibrenmsConfig;
use App\Models\AlertFault;
use App\Models\Eventlog;
use App\Models\User;
use Illuminate\Support\Collection;
use LibreNMS\Alert\AlertRules;
use LibreNMS\Enum\AlertState;
use LibreNMS\Enum\Severity;

final class AcknowledgeFaults
{
    /**
     * Acknowledge (or unacknowledge) faults of one rule and device, and add the message to their notes.
     * The caller must authorize the user.
     *
     * @param  AlertFault  $fault  the fault the user acted on
     * @param  Collection<int, AlertFault>  $targets  all faults to change
     */
    public function execute(AlertFault $fault, Collection $targets, bool $acknowledge, User $user, ?string $message, bool $untilClear): bool
    {
        $description = $acknowledge ? 'Ack' : 'UnAck';
        $timestamp = date(LibrenmsConfig::get('dateformat.long'));

        $saved = false;
        foreach ($targets as $target) {
            $target->state = $acknowledge ? AlertState::ACKNOWLEDGED : AlertState::ACTIVE;
            $target->open = 1;
            $info = $target->info ?: [];
            $info['until_clear'] = $untilClear;
            $target->info = $info;
            $target->note = trim($target->note . PHP_EOL . "$timestamp - $description ($user->username) $message");
            $saved = $target->save() || $saved;
        }

        if ($saved) {
            $fault->loadMissing('rule');
            if ($fault->rule) {
                new AlertRules($fault->device_id)->syncAlertState($fault->rule);
            }

            $act = strtolower($description) . 'nowledged';
            Eventlog::log("$user->username $act alert {$fault->rule?->name} note: $message", $fault->device_id, 'alert', Severity::Info, $fault->id);
        }

        return $saved;
    }
}
