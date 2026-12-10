<?php

namespace App\Repositories\Interfaces;

use App\Models\DirectAppointment;
use App\Models\DirectAppointmentPayment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Read access to a supervisor team's data. Every query takes the team's technician ids (users.tech_id). */
interface SupervisorRepositoryInterface
{
    public function teamAppointments(Collection $techIds): Builder;

    /** By appointment id or book_id, only inside the team. */
    public function findTeamAppointment(Collection $techIds, string $key, array $with = []): ?DirectAppointment;

    public function teamPayments(Collection $techIds): Builder;

    public function findTeamPayment(Collection $techIds, int $paymentId): ?DirectAppointmentPayment;
}
