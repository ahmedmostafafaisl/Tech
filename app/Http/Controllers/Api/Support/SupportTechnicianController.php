<?php

namespace App\Http\Controllers\Api\Support;

use App\Http\Controllers\Api\NewDirectIntegrationController;
use App\Http\Controllers\Controller;
use App\Repositories\Interfaces\DashboardRepositoryInterface;
use App\Services\Direct_appointment\DirectAppointmentService;
use App\Services\DY365\DyService;
use App\Services\Logs\UserLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Support panel — technicians: the local list, the live DY365 list, and syncing all / one. */
class SupportTechnicianController extends Controller
{
    public function __construct(private readonly UserLogService $userLog) {}

    /** GET /support/technicians — local technicians (search: username / phone / tech_id; status; paging). */
    public function index(Request $request, DashboardRepositoryInterface $dashboardRepo): JsonResponse
    {
        $request->validate([
            'status'      => 'nullable|in:active,inactive,Active,Inactive',
            'search'      => 'nullable|string',
            'currentPage' => 'nullable|integer|min:1',
            'per_page'    => 'nullable|integer|min:1|max:100',
        ]);

        return response()->json(['status' => true, 'data' => $dashboardRepo->getAllTechnicians($request)]);
    }

    /** GET /support/technicians/dynamics — every technician as DY365 has them now (all pages). */
    public function dynamics(DyService $dyService): JsonResponse
    {
        $technicians = [];
        $page = 1;

        do {
            $response = $dyService->getTechnicians(['currentPage' => $page, 'pageSize' => 400]);
            $data = $response['data']['Data'] ?? [];
            $batch = $data['Technicians'] ?? [];

            if (! is_array($batch) || $batch === []) {
                break;
            }

            array_push($technicians, ...$batch);
            $pagesTotal = (int) ($data['PagesTotal'] ?? $page);
            $page++;
        } while ($page <= $pagesTotal && $page <= 50);

        return response()->json(['status' => true, 'count' => count($technicians), 'data' => $technicians]);
    }

    /** POST /support/technicians/sync — sync every technician from DY365 (runs in the background). */
    public function syncAll(DirectAppointmentService $service): JsonResponse
    {
        $result = $service->runSyncTechnicians();
        $this->log('support_sync_technicians', 'Support synced all technicians', 'مزامنة جميع الفنيين من الدعم', [], $result->getData(true));

        return $result;
    }

    /** POST /support/technicians/{techId}/sync — sync one technician (DY365 worker / TechnicianRecId). */
    public function syncOne(string $techId): JsonResponse
    {
        $result = app(NewDirectIntegrationController::class)->getSingleTechnician($techId);
        $this->log('support_sync_technician', 'Support synced a technician', 'مزامنة فني من الدعم', ['tech_id' => $techId], $result->getData(true));

        return $result;
    }

    private function log(string $action, string $en, string $ar, array $body, array $response = []): void
    {
        try {
            $this->userLog->create(action: $action, descriptionEn: $en, descriptionAr: $ar, body: $body, userId: Auth::id(), response: $response);
        } catch (\Throwable) {
            // logging must never block the action
        }
    }
}
