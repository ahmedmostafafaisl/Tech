<?php

namespace App\Http\Controllers\Api\Support;

use App\Http\Controllers\Controller;
use App\Http\Requests\Support\SupervisorAlertSettingsRequest;
use App\Models\User;
use App\Services\Supervisor\SupervisorAlertSettings;
use App\Services\Supervisor\SupervisorNoteService;
use Illuminate\Http\JsonResponse;

/** Support panel — supervisor-panel configuration (alert thresholds) and supervisors' notes on technicians. */
class SupportSupervisorPanelController extends Controller
{
    public function alertSettings(): JsonResponse
    {
        return response()->json(['status' => true, 'data' => SupervisorAlertSettings::all()]);
    }

    public function updateAlertSettings(SupervisorAlertSettingsRequest $request): JsonResponse
    {
        $values = SupervisorAlertSettings::update($request->validated());

        app(\App\Services\Logs\UserLogService::class)->create('support_update_supervisor_alert_settings',
            'Updated supervisor alert thresholds', 'تحديث حدود تنبيهات المشرفين', $request->validated(), $request->user()->id);

        return response()->json(['status' => true, 'data' => $values]);
    }

    /** Every supervisor's notes on one technician (approved visibility: Support and super_admin). */
    public function technicianNotes(int $technicianId): JsonResponse
    {
        if (! User::whereKey($technicianId)->where('type', 'tech')->exists()) {
            return response()->json(['status' => false, 'message' => 'Technician not found.'], 404);
        }

        return response()->json(['status' => true, 'data' => SupervisorNoteService::allForTechnician($technicianId)]);
    }
}
