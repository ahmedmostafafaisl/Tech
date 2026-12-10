<?php

namespace App\Http\Controllers\Api\Supervisor;

use App\Http\Controllers\Api\NewDirectIntegrationController;
use App\Http\Controllers\Controller;
use App\Models\DirectAppointment;
use App\Models\User;
use App\Services\DY365\DyService;
use App\Services\Logs\UserLogService;
use App\Services\Supervisor\SupervisorTeam;
use App\Services\TransferOrder\TransferOrderService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Supervisor panel (routes/supervisor.php, /api/supervisor, role: supervisor). A supervisor only ever sees
 * and acts on the technicians in their own team (SupervisorTeam) — any other technician answers 404.
 */
class SupervisorController extends Controller
{
    public function __construct(private readonly UserLogService $userLog) {}

    /**
     * GET /supervisor/technicians { search?, status? }
     * The team as stored here, each with its latest OTP: the code sent to the technician that is not yet used
     * and not yet expired (null otherwise — a used code is deleted). Every call that returns a code is logged.
     */
    public function technicians(Request $request): JsonResponse
    {
        $request->validate(['search' => 'nullable|string|max:100', 'status' => 'nullable|in:active,inactive']);

        $supervisor = $request->user();
        $query = SupervisorTeam::technicians($supervisor)->orderBy('username');

        if ($request->filled('search')) {
            $term = trim($request->search);
            $query->where(fn($q) => $q->where('username', 'like', "%{$term}%")
                ->orWhere('phone', 'like', "%{$term}%")
                ->orWhere('personnel_number', $term)
                ->orWhere('tech_id', $term));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $technicians = $query->get()->map(fn(User $t) => $this->technicianRow($t));

        $revealed = $technicians->filter(fn($t) => $t['latest_otp'] !== null)->pluck('id')->values();

        if ($revealed->isNotEmpty()) {
            $this->log('supervisor_view_otp', 'Supervisor viewed technicians\' OTPs', 'عرض المشرف رموز OTP للفنيين', ['technician_ids' => $revealed]);
        }

        return response()->json(['status' => true, 'count' => $technicians->count(), 'data' => $technicians->values()]);
    }

    /**
     * PATCH /supervisor/technicians/{technicianId}/status { status: active|inactive }
     * Deactivating also signs the technician out of the app (their tokens are revoked).
     */
    public function updateStatus(Request $request, int $technicianId): JsonResponse
    {
        $validated = $request->validate(['status' => 'required|in:active,inactive']);

        $technician = SupervisorTeam::technician($request->user(), $technicianId);

        if (! $technician) {
            return response()->json(['status' => false, 'message' => 'Technician not found in your team.'], 404);
        }

        $before = $technician->status;
        $technician->update(['status' => $validated['status']]);

        if ($validated['status'] === 'inactive') {
            $technician->tokens()->delete();
        }

        $this->log('supervisor_technician_status', 'Supervisor changed a technician\'s status', 'تغيير المشرف حالة فني', [
            'technician_id' => $technician->id,
            'tech_id' => $technician->tech_id,
            'before' => $before,
            'after' => $validated['status'],
        ]);

        return response()->json(['status' => true, 'message' => 'Status updated.', 'data' => $this->technicianRow($technician->fresh(), withOtp: false)]);
    }

    /**
     * GET /supervisor/technicians/dynamics
     * Each team member read live from DY365 — and synced into the database at the same time (same sync as
     * POST new/integration/get-tech/{tech_id}). A member DY365 doesn't return is listed under "failed".
     */
    public function dynamics(Request $request): JsonResponse
    {
        $synced = [];
        $failed = [];

        foreach (SupervisorTeam::technicians($request->user())->whereNotNull('tech_id')->get() as $technician) {
            // The sync writes DY365's status to dy_status only; the local status set here stays as it is.
            $result = app(NewDirectIntegrationController::class)->getSingleTechnician($technician->tech_id)->getData(true);

            if (! empty($result['status'])) {
                $synced[] = $result['data'];
            } else {
                $failed[] = ['id' => $technician->id, 'tech_id' => $technician->tech_id, 'username' => $technician->username, 'message' => $result['message'] ?? null];
            }
        }

        return response()->json(['status' => true, 'synced' => count($synced), 'data' => $synced, 'failed' => $failed]);
    }

    /**
     * GET /supervisor/schedule { date (Y-m-d), technician_id? }
     * The team's appointments in DY365 on that day (one technician with technician_id), live from DY365.
     */
    public function schedule(Request $request, DyService $dyService): JsonResponse
    {
        $validated = $request->validate([
            'date'          => 'required|date_format:Y-m-d',
            'technician_id' => 'nullable|integer',
        ]);

        $supervisor = $request->user();
        $technicians = isset($validated['technician_id'])
            ? collect([SupervisorTeam::technician($supervisor, (int) $validated['technician_id'])])->filter()
            : SupervisorTeam::technicians($supervisor)->whereNotNull('tech_id')->get();

        if (isset($validated['technician_id']) && $technicians->isEmpty()) {
            return response()->json(['status' => false, 'message' => 'Technician not found in your team.'], 404);
        }

        $schedule = [];

        foreach ($technicians as $technician) {
            $response = $dyService->getTechnicianAppointmentsNew([
                'worker'      => $technician->tech_id,
                'currentPage' => 1,
                'pageSize'    => 100,
                'fromDate'    => $validated['date'],
                'toDate'      => $validated['date'],
            ]);

            $schedule[] = [
                'technician'   => $technician->only(['id', 'username', 'phone', 'tech_id']),
                'available'    => $response !== null && ($response['Status'] ?? false) === true,
                'appointments' => $response['Data']['Appointments'] ?? [],
            ];
        }

        return response()->json(['status' => true, 'date' => $validated['date'], 'data' => $schedule]);
    }

    /**
     * GET /supervisor/direct-appointments { technician_id?, search?, status?, from_date?, to_date?, page?, per_page? }
     * The team's direct appointments (one technician with technician_id), newest first, paginated, with
     * payments and lines. search matches book_id, sales_order_id, customer phone / id.
     */
    public function directAppointments(Request $request): JsonResponse
    {
        $request->validate([
            'technician_id' => 'nullable|integer',
            'search'        => 'nullable|string|max:100',
            'status'        => 'nullable|string',
            'from_date'     => 'nullable|date_format:Y-m-d',
            'to_date'       => 'nullable|date_format:Y-m-d|after_or_equal:from_date',
            'page'          => 'nullable|integer|min:1',
            'per_page'      => 'nullable|integer|min:1|max:100',
        ]);

        $supervisor = $request->user();

        if ($request->filled('technician_id')) {
            $technician = SupervisorTeam::technician($supervisor, (int) $request->technician_id);

            if (! $technician) {
                return response()->json(['status' => false, 'message' => 'Technician not found in your team.'], 404);
            }

            $techIds = collect([(string) $technician->tech_id]);
        } else {
            $techIds = SupervisorTeam::techIds($supervisor);
        }

        // Appointment columns only — no relations. Payments and lines: GET /direct-appointments/{id}.
        $query = DirectAppointment::query()->whereIn('tech_id', $techIds->all());

        if ($request->filled('search')) {
            $term = trim($request->search);
            $query->where(fn($q) => $q->where('book_id', 'like', "%{$term}%")
                ->orWhere('sales_order_id', 'like', "%{$term}%")
                ->orWhere('customer_phone', 'like', "%{$term}%")
                ->orWhere('customer_id', $term));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('from_date')) {
            $query->where('created_at', '>=', Carbon::parse($request->from_date)->startOfDay());
        }

        if ($request->filled('to_date')) {
            $query->where('created_at', '<=', Carbon::parse($request->to_date)->endOfDay());
        }

        $paginator = $query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($request->per_page ?: 20), ['*'], 'page', (int) ($request->page ?: 1));

        return response()->json([
            'status' => true,
            'data' => [
                // setAppends([]): related_appointment queries the lines per row; it is in the single view.
                'items' => collect($paginator->items())->each->setAppends([])->values(),
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'total_pages'  => $paginator->lastPage(),
                    'per_page'     => $paginator->perPage(),
                    'total_items'  => $paginator->total(),
                ],
            ],
        ]);
    }

    /**
     * GET /api/supervisor/direct-appointments/{appointment} — one appointment of the team with its payments and
     * lines. {appointment} is the appointment id or its book_id (e.g. APP001765741).
     */
    public function showDirectAppointment(Request $request, string $appointment): JsonResponse
    {
        $techIds = SupervisorTeam::techIds($request->user());

        $found = DirectAppointment::with(['payments', 'lines'])
            ->whereIn('tech_id', $techIds->all())
            ->where(fn($q) => ctype_digit($appointment)
                ? $q->whereKey((int) $appointment)->orWhere('book_id', $appointment)
                : $q->where('book_id', $appointment))
            ->orderByDesc('id')
            ->first();

        if (! $found) {
            return response()->json(['status' => false, 'message' => 'Direct appointment not found in your team.'], 404);
        }

        return response()->json(['status' => true, 'data' => $found]);
    }

    /**
     * GET /supervisor/technicians/{technicianId}/transfers { currentPage?, pageSize?, searchTerm? }
     * The technician's transfer orders in DY365 — warehouse to technician, technician to warehouse, and
     * technician to technician — with the local status, same as the technician's own transfers screen.
     */
    public function transfers(Request $request, int $technicianId, TransferOrderService $transfers): JsonResponse
    {
        $request->validate([
            'currentPage' => 'nullable|integer|min:1',
            'pageSize'    => 'nullable|integer|min:1|max:100',
            'searchTerm'  => 'nullable|string|max:100',
        ]);

        $technician = SupervisorTeam::technician($request->user(), $technicianId);

        if (! $technician) {
            return response()->json(['status' => false, 'message' => 'Technician not found in your team.'], 404);
        }

        $result = $transfers->getTechnicianTransfersWithLocalStatus(
            $technician->tech_id,
            (int) $request->input('currentPage', 1),
            (int) $request->input('pageSize', 30),
            (string) $request->input('searchTerm', '')
        );

        if ($result === false) {
            return response()->json(['status' => false, 'message' => 'DY365 did not return the transfers. Please try again.'], 503);
        }

        return response()->json(['status' => true, 'technician' => $technician->only(['id', 'username', 'tech_id']), 'data' => $result]);
    }

    private function technicianRow(User $technician, bool $withOtp = true): array
    {
        $pending = $withOtp
            && $technician->otp
            && $technician->otp_expires_at
            && $technician->otp_expires_at->isFuture();

        return [
            'id'                => $technician->id,
            'username'          => $technician->username,
            'phone'             => $technician->phone,
            'personnel_number'  => $technician->personnel_number,
            'tech_id'           => $technician->tech_id,
            'status'            => $technician->status,
            'dy_status'         => $technician->dy_status,
            'latest_otp'        => $pending ? $technician->otp : null,
            'otp_expires_at'    => $pending ? $technician->otp_expires_at->toDateTimeString() : null,
        ];
    }

    private function log(string $action, string $en, string $ar, array $body): void
    {
        try {
            $this->userLog->create(action: $action, descriptionEn: $en, descriptionAr: $ar, body: $body, userId: Auth::id());
        } catch (\Throwable) {
            // logging must never block the action
        }
    }
}
