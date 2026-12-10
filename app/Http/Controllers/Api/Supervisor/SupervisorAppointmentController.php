<?php

namespace App\Http\Controllers\Api\Supervisor;

use App\Http\Controllers\Controller;
use App\Http\Requests\Supervisor\ListTeamAppointmentsRequest;
use App\Services\Supervisor\SupervisorAppointmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Supervisor panel — team direct appointments: list (columns only), view (payments + lines), diagnostics and
 * the safe actions. {appointment} is the appointment id or book_id. Logic: SupervisorAppointmentService.
 */
class SupervisorAppointmentController extends Controller
{
    use PaginatesForSupervisor;

    public function __construct(private readonly SupervisorAppointmentService $appointments) {}

    public function index(ListTeamAppointmentsRequest $request): JsonResponse
    {
        return $this->paginated($this->appointments->paginate($request->user(), $request->validated()));
    }

    public function show(Request $request, string $appointment): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->appointments->show($request->user(), $appointment)]);
    }

    public function diagnostics(Request $request, string $appointment): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->appointments->diagnose($request->user(), $appointment)]);
    }

    public function retryCompletion(Request $request, string $appointment): JsonResponse
    {
        $result = $this->appointments->retryCompletion($request->user(), $appointment);

        return response()->json($result, $result['status'] ? 200 : 422);
    }

    public function resendAttachments(Request $request, string $appointment): JsonResponse
    {
        return response()->json([
            'status' => true,
            'message' => 'Attachments queued for DY365.',
            'data' => $this->appointments->resendAttachments($request->user(), $appointment),
        ]);
    }

    public function resendInvoice(Request $request, string $appointment): JsonResponse
    {
        return response()->json([
            'status' => true,
            'message' => "Invoice queued for WhatsApp to the appointment's customer phone.",
            'data' => $this->appointments->resendInvoice($request->user(), $appointment),
        ], 202);
    }
}
