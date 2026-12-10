<?php

namespace App\Services\Supervisor;

use App\Exceptions\Supervisor\NotInTeamException;
use App\Models\DirectAppointment;
use App\Models\DirectAppointmentPayment;
use App\Models\User;
use App\Repositories\Interfaces\SupervisorRepositoryInterface;
use Illuminate\Support\Collection;

/**
 * The single gate for "is this inside the supervisor's team?". Every supervisor service resolves technicians,
 * appointments and payments through here; anything outside the team throws NotInTeamException (404).
 */
class SupervisorScope
{
    public function __construct(private readonly SupervisorRepositoryInterface $repository) {}

    public function techIds(User $supervisor): Collection
    {
        return SupervisorTeam::techIds($supervisor);
    }

    public function technicianOrFail(User $supervisor, int $technicianId): User
    {
        return SupervisorTeam::technician($supervisor, $technicianId) ?? throw new NotInTeamException('Technician');
    }

    public function appointmentOrFail(User $supervisor, string $key, array $with = []): DirectAppointment
    {
        return $this->repository->findTeamAppointment($this->techIds($supervisor), $key, $with)
            ?? throw new NotInTeamException('Direct appointment');
    }

    public function paymentOrFail(User $supervisor, int $paymentId): DirectAppointmentPayment
    {
        return $this->repository->findTeamPayment($this->techIds($supervisor), $paymentId)
            ?? throw new NotInTeamException('Payment');
    }

    /** Team tech ids, or only the given team member's (throws when not in the team). */
    public function techIdsFor(User $supervisor, ?int $technicianId): Collection
    {
        if ($technicianId === null) {
            return $this->techIds($supervisor);
        }

        return collect([(string) $this->technicianOrFail($supervisor, $technicianId)->tech_id]);
    }
}
