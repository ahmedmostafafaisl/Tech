<?php

namespace App\Http\Controllers\Api\Supervisor;

use App\Http\Controllers\Controller;
use App\Http\Requests\Supervisor\DailySummaryRequest;
use App\Http\Requests\Supervisor\TeamKpiRequest;
use App\Http\Requests\Supervisor\TechnicianNoteRequest;
use App\Http\Requests\Supervisor\TimelineRequest;
use App\Http\Requests\Supervisor\UpdateTechnicianStatusRequest;
use App\Services\Supervisor\SupervisorNoteService;
use App\Services\Supervisor\SupervisorReportService;
use App\Services\Supervisor\TeamKpiService;
use App\Services\Supervisor\TechnicianStatusService;
use App\Services\Supervisor\TechnicianTimelineService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Supervisor panel — technician management: status (with reason / suspension), timeline, notes, KPIs, reports. */
class SupervisorTechnicianManagementController extends Controller
{
    public function __construct(
        private readonly TechnicianStatusService $statuses,
        private readonly TechnicianTimelineService $timeline,
        private readonly SupervisorNoteService $notes,
        private readonly TeamKpiService $kpis,
        private readonly SupervisorReportService $reports,
    ) {}

    public function updateStatus(UpdateTechnicianStatusRequest $request, int $technicianId): JsonResponse
    {
        $data = $request->validated();

        return response()->json([
            'status' => true,
            'message' => isset($data['until']) ? 'Technician suspended until the given date.' : 'Technician status updated.',
            'data' => $this->statuses->change($request->user(), $technicianId, $data['status'], $data['reason'], $data['until'] ?? null),
        ]);
    }

    public function statusHistory(Request $request, int $technicianId): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->statuses->history($request->user(), $technicianId)]);
    }

    public function timeline(TimelineRequest $request, int $technicianId): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->timeline->forTechnician(
            $request->user(), $technicianId, (int) ($request->days ?: 14), (int) ($request->limit ?: 200)
        )]);
    }

    public function notes(Request $request, int $technicianId): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->notes->list($request->user(), $technicianId)]);
    }

    public function storeNote(TechnicianNoteRequest $request, int $technicianId): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->notes->create($request->user(), $technicianId, $request->validated()['body'])], 201);
    }

    public function updateNote(TechnicianNoteRequest $request, int $technicianId, int $noteId): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->notes->update($request->user(), $technicianId, $noteId, $request->validated()['body'])]);
    }

    public function deleteNote(Request $request, int $technicianId, int $noteId): JsonResponse
    {
        $this->notes->delete($request->user(), $technicianId, $noteId);

        return response()->json(['status' => true]);
    }

    public function kpis(TeamKpiRequest $request): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->kpis->forSupervisor(
            $request->user(), $request->from, $request->to, $request->filled('technician_id') ? (int) $request->technician_id : null
        )]);
    }

    public function exportKpis(TeamKpiRequest $request): BinaryFileResponse
    {
        return $this->reports->export($request->user(), $request->from, $request->to);
    }

    public function dailySummary(DailySummaryRequest $request): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->reports->dailySummary($request->user(), $request->date)]);
    }
}
