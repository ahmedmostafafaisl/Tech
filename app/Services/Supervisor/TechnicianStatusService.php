<?php

namespace App\Services\Supervisor;

use App\Exceptions\ActionRefusedException;
use App\Models\TechnicianStatusChange;
use App\Models\User;
use App\Services\Logs\UserLogService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Technician status changes made from the supervisor panel: a reason is mandatory and every change is kept in
 * technician_status_changes. Deactivating with "until" is a temporary suspension.
 *
 * Restoration ("restore only if untouched"): when the end date passes, the technician is reactivated only if
 * the suspension is still the latest change and the technician is still inactive. Any later status change,
 * by anyone and through any endpoint, cancels the pending restore (User model hook -> cancelOpenSuspensions).
 * Due suspensions are restored by `supervisors:restore-suspensions` and, as a fallback when the scheduler is
 * not running, when the technician tries to sign in and when the supervisor lists the team.
 */
class TechnicianStatusService
{
    public const MAX_SUSPENSION_DAYS = 90;

    public function __construct(private readonly SupervisorScope $scope, private readonly SupervisorAudit $audit) {}

    public function change(User $supervisor, int $technicianId, string $status, string $reason, ?string $until = null): array
    {
        $technician = $this->scope->technicianOrFail($supervisor, $technicianId);
        $untilAt = $until ? Carbon::parse($until) : null;

        if ($untilAt && $status !== 'inactive') {
            throw new ActionRefusedException('An end date ("until") is only for a temporary suspension (status inactive).');
        }

        if ($untilAt && ($untilAt->lte(now()) || $untilAt->gt(now()->addDays(self::MAX_SUSPENSION_DAYS)))) {
            throw new ActionRefusedException('The suspension end date must be in the future and within ' . self::MAX_SUSPENSION_DAYS . ' days.');
        }

        if ($technician->status === $status && ! $untilAt) {
            throw new ActionRefusedException("The technician is already {$status}.", 422);
        }

        $from = $technician->status;

        $record = DB::transaction(function () use ($technician, $supervisor, $status, $reason, $untilAt, $from) {
            if ($technician->status !== $status) {
                $technician->status = $status;
                $technician->save(); // cancels older open suspensions; deactivation revokes every token (User model)
            } else {
                self::cancelOpenSuspensions($technician->id); // re-suspension with a new end date
            }

            return TechnicianStatusChange::create([
                'technician_id'   => $technician->id,
                'changed_by'      => $supervisor->id,
                'from_status'     => $from,
                'to_status'       => $status,
                'reason'          => $reason,
                'suspended_until' => $untilAt,
            ]);
        });

        $this->audit->record($supervisor, $untilAt ? 'suspend_technician' : 'update_technician_status',
            $untilAt ? 'Supervisor suspended a technician temporarily' : 'Supervisor changed technician status',
            $untilAt ? 'إيقاف مؤقت لفني من المشرف' : 'تغيير حالة فني من المشرف',
            [
                'technician_id'   => $technician->id,
                'from'            => $from,
                'to'              => $status,
                'reason'          => $reason,
                'suspended_until' => $untilAt?->toDateTimeString(),
                'change_id'       => $record->id,
            ]);

        return [
            'technician' => $technician->fresh()->only(['id', 'username', 'status', 'dy_status']),
            'change'     => $this->present($record),
        ];
    }

    public function history(User $supervisor, int $technicianId, int $limit = 50): array
    {
        $technician = $this->scope->technicianOrFail($supervisor, $technicianId);

        return TechnicianStatusChange::with('changedBy:id,username')
            ->where('technician_id', $technician->id)
            ->latest('id')->limit($limit)->get()
            ->map(fn($c) => $this->present($c))->all();
    }

    /** Restores every due suspension (all technicians, or only $technicianIds). Returns how many were restored. */
    public static function restoreDue(?array $technicianIds = null): int
    {
        $restored = 0;

        TechnicianStatusChange::openSuspension()
            ->where('suspended_until', '<=', now())
            ->when($technicianIds !== null, fn($q) => $q->whereIn('technician_id', $technicianIds))
            ->orderBy('id')
            ->get()
            ->each(function (TechnicianStatusChange $suspension) use (&$restored) {
                $restored += DB::transaction(function () use ($suspension) {
                    $suspension = TechnicianStatusChange::whereKey($suspension->id)->lockForUpdate()->first();
                    $technician = User::whereKey($suspension->technician_id)->lockForUpdate()->first();

                    if (! $suspension || $suspension->restored_at || $suspension->cancelled_at || ! $technician) {
                        return 0;
                    }

                    $latestId = TechnicianStatusChange::where('technician_id', $technician->id)->max('id');

                    // Untouched = still the latest recorded change AND the technician is still inactive.
                    if ((int) $latestId !== (int) $suspension->id || $technician->status !== 'inactive') {
                        $suspension->update(['cancelled_at' => now()]);

                        return 0;
                    }

                    $suspension->update(['restored_at' => now()]);
                    $technician->status = 'active';
                    $technician->save();

                    TechnicianStatusChange::create([
                        'technician_id' => $technician->id,
                        'changed_by'    => null,
                        'from_status'   => 'inactive',
                        'to_status'     => 'active',
                        'reason'        => "Temporary suspension #{$suspension->id} ended",
                    ]);

                    // user_logs.user_id is required: attribute the automatic restore to whoever set the suspension.
                    app(UserLogService::class)->create('technician_suspension_restored', 'Temporary suspension ended; technician reactivated',
                        'انتهاء الإيقاف المؤقت وإعادة تفعيل الفني',
                        ['technician_id' => $technician->id, 'change_id' => $suspension->id, 'automatic' => true],
                        $suspension->changed_by ?? $technician->id);

                    return 1;
                });
            });

        return $restored;
    }

    /** Called by the User model whenever a status changes outside a restore: a later change wins. */
    public static function cancelOpenSuspensions(int $technicianId): void
    {
        TechnicianStatusChange::openSuspension()->where('technician_id', $technicianId)->update(['cancelled_at' => now()]);
    }

    private function present(TechnicianStatusChange $c): array
    {
        return [
            'id'              => $c->id,
            'from_status'     => $c->from_status,
            'to_status'       => $c->to_status,
            'reason'          => $c->reason,
            'changed_by'      => $c->changedBy?->only(['id', 'username']) ?? ($c->changed_by ? ['id' => $c->changed_by] : null),
            'suspended_until' => $c->suspended_until?->toDateTimeString(),
            'restored_at'     => $c->restored_at?->toDateTimeString(),
            'cancelled_at'    => $c->cancelled_at?->toDateTimeString(),
            'created_at'      => $c->created_at?->toDateTimeString(),
        ];
    }
}
