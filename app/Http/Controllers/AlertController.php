<?php

namespace App\Http\Controllers;

use App\Actions\Alerts\AcknowledgeFaults;
use App\Models\Alert;
use App\Models\AlertFault;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LibreNMS\Alert\AlertUtil;
use LibreNMS\Enum\AlertState;

class AlertController extends Controller
{
    public function showNote(AlertFault $fault): JsonResponse
    {
        $alert = Alert::query()->where('rule_id', $fault->rule_id)->where('device_id', $fault->device_id)->first();
        abort_unless($alert !== null, 403, __('You are not authorised to access this alert'));
        $this->authorize('view', $alert);

        return response()->json([
            'status' => 'ok',
            'message' => __('Alert note retrieved'),
            'note' => (string) $fault->note,
        ]);
    }

    public function updateNote(Request $request, AlertFault $fault): JsonResponse
    {
        $alert = Alert::query()->where('rule_id', $fault->rule_id)->where('device_id', $fault->device_id)->first();
        abort_unless($alert !== null, 403, __('You are not authorised to access this alert'));
        $this->authorize('update', $alert);

        $validated = $request->validate(['note' => 'nullable|string']);
        $note = strip_tags($validated['note'] ?? '');

        $rule = $fault->rule;
        $targets = AlertFault::query();
        if ($rule !== null && AlertUtil::shouldNotifyPerEntity($rule, AlertUtil::openEntityCountForRuleDevice($rule->id, $fault->device_id))) {
            $targets->whereKey($fault->id);
        } else {
            $targets->where('rule_id', $fault->rule_id)->where('device_id', $fault->device_id)->open();
        }

        // The database may report zero changed rows when the target notes already match.
        abort_if($targets->update(['note' => $note]) === 0 && ! $targets->exists(), 409, __('Could not update note'));

        return response()->json([
            'status' => 'ok',
            'message' => __('Note updated'),
            'note' => $note,
        ]);
    }

    public function ack(Request $request, AlertFault $fault, AcknowledgeFaults $acknowledgeFaults): JsonResponse
    {
        // the rule-level alert may be gone (stale rule), so authorize against the fault's device regardless
        $this->authorize('update', Alert::query()->firstOrNew(['rule_id' => $fault->rule_id, 'device_id' => $fault->device_id]));

        $this->validate($request, [
            'state' => 'required|int',
            'ack_msg' => 'nullable|string',
            'ack_until_clear' => 'nullable|in:0,1,true,false',
        ]);

        $state = $request->input('state');
        $state_description = '';
        $newState = null;
        if ($state == AlertState::ACKNOWLEDGED) {
            $newState = AlertState::ACTIVE;
            $state_description = 'UnAck';
        } elseif ($state >= AlertState::ACTIVE) {
            $newState = AlertState::ACKNOWLEDGED;
            $state_description = 'Ack';
        }

        if ($newState === null) {
            return response()->json([
                'message' => 'Fault has not been acknowledged.',
                'status' => 'error',
            ]);
        }

        $fault->loadMissing('rule');
        $rule = $fault->rule;
        $openCount = $rule !== null
            ? AlertUtil::openEntityCountForRuleDevice($rule->id, (int) $fault->device_id)
            : 1;
        $targets = ($rule !== null && AlertUtil::shouldNotifyPerEntity($rule, $openCount))
            ? collect([$fault])
            : AlertFault::query()->where('rule_id', $fault->rule_id)->where('device_id', $fault->device_id)->where('open', 1)->get();

        $saved = $acknowledgeFaults->execute(
            $fault,
            $targets,
            $newState === AlertState::ACKNOWLEDGED,
            $request->user(),
            $request->input('ack_msg'),
            filter_var($request->input('ack_until_clear'), FILTER_VALIDATE_BOOLEAN),
        );

        if ($saved) {
            return response()->json([
                'message' => "Fault {$state_description}nowledged.",
                'status' => 'ok',
            ]);
        }

        return response()->json([
            'message' => 'Fault has not been acknowledged.',
            'status' => 'error',
        ]);
    }
}
