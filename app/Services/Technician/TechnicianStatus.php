<?php

namespace App\Services\Technician;

use App\Models\User;

/**
 * Who owns a technician's status.
 *
 * users.status is the LOCAL, operational status (what login and every app check use). It is set by
 * supervisors / admins and is never overwritten by a DY365 sync. users.dy_status is DY365's own value; the
 * syncs (full, scheduled, single) write only that. The one exception: a technician created for the first
 * time by a sync starts with DY365's status, since there is no local decision yet.
 */
final class TechnicianStatus
{
    /** DY365 "Active" / "Inactive" (any case) -> local "active" / "inactive". Anything else -> "inactive". */
    public static function fromDynamics(mixed $dyStatus): string
    {
        return strtolower(trim((string) $dyStatus)) === 'active' ? 'active' : 'inactive';
    }

    /**
     * Applies one DY365 technician record's status to a user just saved by a sync: always records dy_status;
     * sets the local status only when the user was created by this sync.
     */
    public static function applySynced(User $user, mixed $dyStatus): void
    {
        $user->dy_status = $dyStatus !== null ? (string) $dyStatus : null;

        if ($user->wasRecentlyCreated) {
            $user->status = self::fromDynamics($dyStatus);
        }

        if ($user->isDirty(['dy_status', 'status'])) {
            $user->save();
        }
    }
}
