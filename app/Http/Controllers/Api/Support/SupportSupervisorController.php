<?php

namespace App\Http\Controllers\Api\Support;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\SupervisorTechnician;
use App\Models\User;
use App\Services\Auth\DefaultOtp;
use App\Services\Logs\UserLogService;
use App\Services\Supervisor\SupervisorTeam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Support panel — supervisors, their teams, and the supervisor default OTP (routes/support.php,
 * /api/support/supervisors). A technician belongs to at most one supervisor.
 */
class SupportSupervisorController extends Controller
{
    public function __construct(private readonly UserLogService $userLog) {}

    /** GET /support/supervisors */
    public function index(): JsonResponse
    {
        $supervisors = User::role('supervisor')
            ->select('id', 'username', 'phone', 'email', 'status', 'created_at')
            ->orderBy('username')
            ->get()
            ->map(fn(User $s) => $s->toArray() + [
                'team_size' => SupervisorTechnician::where('supervisor_id', $s->id)->count(),
            ]);

        return response()->json(['status' => true, 'data' => $supervisors]);
    }

    /** POST /support/supervisors { username, phone, email? } — supervisors log in with phone + OTP. */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'username' => 'required|string|max:255',
            'phone'    => 'required|string|max:20',
            'email'    => 'nullable|email|max:255|unique:users,email',
        ]);

        $phone = DefaultOtp::normalizePhone($validated['phone']);

        if (User::whereIn('phone', SupervisorTeam::phoneVariants($validated['phone']))->exists()) {
            return response()->json(['status' => false, 'message' => 'A user with this phone already exists. Give that user the supervisor role instead.'], 409);
        }

        $supervisor = DB::transaction(function () use ($validated, $phone) {
            $user = User::create([
                'username' => $validated['username'],
                'phone'    => $phone,
                'email'    => $validated['email'] ?? null,
                // Supervisors never use a password (phone + OTP only); a random one keeps password login closed.
                'password' => bcrypt(Str::random(40)),
                'type'     => 'employee',
                'role'     => 'supervisor',
                'status'   => 'active',
            ]);
            $user->assignRole('supervisor');

            return $user;
        });

        $this->log('support_create_supervisor', 'Support created a supervisor', 'إنشاء مشرف من الدعم', ['supervisor_id' => $supervisor->id, 'phone' => $phone]);

        return response()->json(['status' => true, 'message' => 'Supervisor created.', 'data' => $supervisor->only(['id', 'username', 'phone', 'email', 'status'])], 201);
    }

    /** PUT /support/supervisors/{id} { username?, phone?, email?, status? } */
    public function update(Request $request, int $id): JsonResponse
    {
        $supervisor = $this->supervisor($id);

        if (! $supervisor) {
            return response()->json(['status' => false, 'message' => 'Supervisor not found.'], 404);
        }

        $validated = $request->validate([
            'username' => 'sometimes|string|max:255',
            'phone'    => 'sometimes|string|max:20',
            'email'    => ['sometimes', 'nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($supervisor->id)],
            'status'   => 'sometimes|in:active,inactive',
        ]);

        // The phone is the supervisor's login (OTP goes to it), so changing it hands the account to whoever
        // owns the new number: super_admin only.
        if (isset($validated['phone'])
            && DefaultOtp::normalizePhone($validated['phone']) !== DefaultOtp::normalizePhone((string) $supervisor->phone)
            && ! $request->user()->hasRole('super_admin')) {
            return response()->json(['status' => false, 'message' => "Only a super admin can change a supervisor's phone."], 403);
        }

        if (isset($validated['phone'])) {
            $taken = User::whereIn('phone', SupervisorTeam::phoneVariants($validated['phone']))->whereKeyNot($supervisor->id)->exists();

            if ($taken) {
                return response()->json(['status' => false, 'message' => 'Another user already has this phone.'], 409);
            }

            $validated['phone'] = DefaultOtp::normalizePhone($validated['phone']);
        }

        $before = $supervisor->only(array_keys($validated));
        $supervisor->update($validated);

        // A deactivated supervisor is signed out everywhere (also done by the User model on any deactivation).
        if (($validated['status'] ?? null) === 'inactive') {
            $supervisor->tokens()->delete();
        }

        $this->log('support_update_supervisor', 'Support edited a supervisor', 'تعديل مشرف من الدعم', ['supervisor_id' => $supervisor->id, 'before' => $before, 'after' => $validated]);

        return response()->json(['status' => true, 'message' => 'Supervisor updated.', 'data' => $supervisor->fresh()->only(['id', 'username', 'phone', 'email', 'status'])]);
    }

    /** GET /support/supervisors/{id}/technicians */
    public function team(int $id): JsonResponse
    {
        $supervisor = $this->supervisor($id);

        if (! $supervisor) {
            return response()->json(['status' => false, 'message' => 'Supervisor not found.'], 404);
        }

        $team = SupervisorTeam::technicians($supervisor)
            ->select('id', 'username', 'phone', 'personnel_number', 'tech_id', 'technician_rec_id', 'status', 'dy_status')
            ->orderBy('username')
            ->get();

        return response()->json(['status' => true, 'data' => ['supervisor' => $supervisor->only(['id', 'username', 'phone']), 'technicians' => $team]]);
    }

    /**
     * POST /support/supervisors/with-team — creates a supervisor and its team in one step (super_admin only).
     * { username, phone, email?, technicians: [phone | personnel number | RecId, ...], move? }
     *
     * All or nothing: if any technician is not found, matches more than one technician, or is already in
     * another team (and move is not true), nothing is created and the problems are returned (422).
     */
    public function storeWithTeam(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'username'      => 'required|string|max:255',
            'phone'         => 'required|string|max:20',
            'email'         => 'nullable|email|max:255|unique:users,email',
            'technicians'   => 'required|array|min:1|max:200',
            'technicians.*' => 'required|string|max:50',
            'move'          => 'sometimes|boolean',
        ]);

        $phone = DefaultOtp::normalizePhone($validated['phone']);

        if (User::whereIn('phone', SupervisorTeam::phoneVariants($validated['phone']))->exists()) {
            return response()->json(['status' => false, 'message' => 'A user with this phone already exists. Give that user the supervisor role instead.'], 409);
        }

        $failed = null;

        try {
            $outcome = DB::transaction(function () use ($validated, $phone, $request, &$failed) {
                $supervisor = User::create([
                    'username' => $validated['username'],
                    'phone'    => $phone,
                    'email'    => $validated['email'] ?? null,
                    'password' => bcrypt(Str::random(40)), // phone + OTP only
                    'type'     => 'employee',
                    'role'     => 'supervisor',
                    'status'   => 'active',
                ]);
                $supervisor->assignRole('supervisor');

                $team = $this->assignIdentifiers($supervisor, $validated['technicians'], $request->boolean('move'));

                if ($team['not_found'] || $team['ambiguous'] || $team['in_other_team']) {
                    $failed = $team;

                    // Rolls back the supervisor and every assignment made above.
                    throw new \RuntimeException('supervisor team incomplete');
                }

                return ['supervisor' => $supervisor, 'team' => $team];
            });
        } catch (\RuntimeException $e) {
            if ($failed === null) {
                throw $e;
            }
            $outcome = null;
        }

        if ($outcome === null) {
            return response()->json([
                'status'  => false,
                'message' => 'Supervisor not created: fix the technicians below (not found, ambiguous, or already in another team — send move=true to move them).',
                'errors'  => array_filter([
                    'not_found'     => $failed['not_found'],
                    'ambiguous'     => $failed['ambiguous'],
                    'in_other_team' => $failed['in_other_team'],
                ]),
            ], 422);
        }

        $supervisor = $outcome['supervisor'];

        $this->log('support_create_supervisor_with_team', 'Created a supervisor with a team', 'إنشاء مشرف مع فريقه', [
            'supervisor_id' => $supervisor->id,
            'phone'         => $phone,
            'result'        => $outcome['team'],
        ]);

        return response()->json([
            'status'  => true,
            'message' => 'Supervisor created with team.',
            'data'    => [
                'supervisor' => $supervisor->only(['id', 'username', 'phone', 'email', 'status']),
                'team'       => SupervisorTeam::technicians($supervisor)->get()
                    ->map->only(['id', 'username', 'phone', 'personnel_number', 'tech_id', 'technician_rec_id', 'status', 'dy_status'])->values(),
                'result'     => $outcome['team'],
            ],
        ], 201);
    }

    /**
     * POST /support/supervisors/{id}/technicians { identifiers: [...], move?: bool }
     * Each identifier may be a phone, personnel number or DY365 RecId. A technician already in ANOTHER
     * supervisor's team is only moved when "move": true; otherwise it is reported under "in_other_team".
     */
    public function assign(Request $request, int $id): JsonResponse
    {
        $supervisor = $this->supervisor($id);

        if (! $supervisor) {
            return response()->json(['status' => false, 'message' => 'Supervisor not found.'], 404);
        }

        $validated = $request->validate([
            'identifiers'   => 'required|array|min:1|max:200',
            'identifiers.*' => 'required|string|max:50',
            'move'          => 'sometimes|boolean',
        ]);

        $result = DB::transaction(fn() => $this->assignIdentifiers($supervisor, $validated['identifiers'], $request->boolean('move')));

        $this->log('support_assign_team', 'Support assigned technicians to a supervisor', 'تعيين فنيين لمشرف من الدعم', ['supervisor_id' => $supervisor->id, 'result' => $result]);

        return response()->json(['status' => true, 'data' => $result]);
    }

    /** DELETE /support/supervisors/{id}/technicians { identifiers: [...] } — removes them from this team. */
    public function unassign(Request $request, int $id): JsonResponse
    {
        $supervisor = $this->supervisor($id);

        if (! $supervisor) {
            return response()->json(['status' => false, 'message' => 'Supervisor not found.'], 404);
        }

        $validated = $request->validate([
            'identifiers'   => 'required|array|min:1|max:200',
            'identifiers.*' => 'required|string|max:50',
        ]);

        $removed = [];
        $notInTeam = [];

        foreach (array_unique($validated['identifiers']) as $identifier) {
            $ids = SupervisorTeam::findTechnicians($identifier)->pluck('id');
            $deleted = SupervisorTechnician::where('supervisor_id', $supervisor->id)->whereIn('technician_id', $ids)->delete();

            $deleted > 0 ? $removed[] = $identifier : $notInTeam[] = $identifier;
        }

        $this->log('support_unassign_team', 'Support removed technicians from a supervisor', 'إزالة فنيين من فريق مشرف من الدعم', ['supervisor_id' => $supervisor->id, 'removed' => $removed]);

        return response()->json(['status' => true, 'data' => ['removed' => $removed, 'not_in_team' => $notInTeam]]);
    }

    /** GET /support/supervisors/default-otp — the code itself is never returned. */
    public function defaultOtp(): JsonResponse
    {
        $code = trim((string) Setting::get(SupervisorTeam::KEY_OTP_CODE));

        return response()->json([
            'status' => true,
            'data' => [
                'enabled'    => Setting::isActive(SupervisorTeam::KEY_OTP_ENABLED),
                'code_set'   => DefaultOtp::isValidCode($code),
                'phones'     => array_values(array_diff(DefaultOtp::parsePhones((string) Setting::get(SupervisorTeam::KEY_OTP_PHONES)), ['*'])),
            ],
        ]);
    }

    /**
     * PUT /support/supervisors/default-otp { enabled?, code?, phones? }
     * phones replaces the whole list and must all belong to supervisors. "*" (everyone) is not accepted here.
     */
    public function updateDefaultOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'enabled'  => 'sometimes|boolean',
            'code'     => 'sometimes|string|regex:/^\d{4}$/',
            'phones'   => 'sometimes|array|max:200',
            'phones.*' => 'string|max:20|not_in:*',
        ]);

        if (array_key_exists('phones', $validated)) {
            $normalized = [];

            foreach ($validated['phones'] as $phone) {
                $isSupervisor = User::whereIn('phone', SupervisorTeam::phoneVariants($phone))->get()->contains(fn(User $u) => $u->hasRole('supervisor'));

                if (! $isSupervisor) {
                    return response()->json(['status' => false, 'message' => "{$phone} is not a supervisor's phone."], 422);
                }

                $normalized[] = DefaultOtp::normalizePhone($phone);
            }

            Setting::updateOrCreate(['key' => SupervisorTeam::KEY_OTP_PHONES], ['value' => implode(',', array_unique($normalized))]);
        }

        if (array_key_exists('code', $validated)) {
            Setting::updateOrCreate(['key' => SupervisorTeam::KEY_OTP_CODE], ['value' => $validated['code']]);
        }

        if (array_key_exists('enabled', $validated)) {
            Setting::updateOrCreate(['key' => SupervisorTeam::KEY_OTP_ENABLED], ['value' => $validated['enabled'] ? 'true' : 'false']);
        }

        // The code is never logged.
        $this->log('support_supervisor_default_otp', 'Support changed the supervisor default OTP', 'تعديل رمز OTP الافتراضي للمشرفين من الدعم', [
            'enabled' => $validated['enabled'] ?? null,
            'code_changed' => array_key_exists('code', $validated),
            'phones' => $validated['phones'] ?? null,
        ]);

        return $this->defaultOtp();
    }

    private function supervisor(int $id): ?User
    {
        $user = User::find($id);

        return $user && $user->hasRole('supervisor') ? $user : null;
    }

    private function log(string $action, string $en, string $ar, array $body): void
    {
        try {
            $this->userLog->create(action: $action, descriptionEn: $en, descriptionAr: $ar, body: $body, userId: Auth::id());
        } catch (\Throwable) {
            // logging must never block the action
        }
    }

    /**
     * Puts each identified technician (phone / personnel number / RecId) in $supervisor's team. Call inside a
     * transaction. Returns what happened per identifier: assigned, moved, already_in_team, in_other_team
     * (only when $move is false), not_found, ambiguous.
     */
    private function assignIdentifiers(User $supervisor, array $identifiers, bool $move): array
    {
        $result = ['assigned' => [], 'moved' => [], 'already_in_team' => [], 'in_other_team' => [], 'not_found' => [], 'ambiguous' => []];

        foreach (array_unique($identifiers) as $identifier) {
            $matches = SupervisorTeam::findTechnicians($identifier);

            if ($matches->isEmpty()) {
                $result['not_found'][] = $identifier;
                continue;
            }

            if ($matches->count() > 1) {
                $result['ambiguous'][] = ['identifier' => $identifier, 'technicians' => $matches->map->only(['id', 'username', 'phone', 'personnel_number', 'tech_id'])->values()];
                continue;
            }

            $tech = $matches->first();
            $summary = ['identifier' => $identifier] + $tech->only(['id', 'username', 'phone', 'personnel_number', 'tech_id']);
            $current = SupervisorTechnician::where('technician_id', $tech->id)->lockForUpdate()->first();

            if ($current && (int) $current->supervisor_id === (int) $supervisor->id) {
                $result['already_in_team'][] = $summary;
                continue;
            }

            if ($current && ! $move) {
                $result['in_other_team'][] = $summary + ['current_supervisor_id' => $current->supervisor_id];
                continue;
            }

            if ($current) {
                $fromSupervisorId = $current->supervisor_id;
                $current->update(['supervisor_id' => $supervisor->id, 'assigned_by' => Auth::id()]);
                $result['moved'][] = $summary + ['from_supervisor_id' => $fromSupervisorId];
            } else {
                SupervisorTechnician::create(['supervisor_id' => $supervisor->id, 'technician_id' => $tech->id, 'assigned_by' => Auth::id()]);
                $result['assigned'][] = $summary;
            }
        }

        return $result;
    }

}
