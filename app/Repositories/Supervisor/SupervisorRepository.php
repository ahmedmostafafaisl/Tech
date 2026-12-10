<?php

namespace App\Repositories\Supervisor;

use App\Models\DirectAppointment;
use App\Models\DirectAppointmentPayment;
use App\Repositories\Interfaces\SupervisorRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class SupervisorRepository implements SupervisorRepositoryInterface
{
    public function teamAppointments(Collection $techIds): Builder
    {
        return DirectAppointment::query()->whereIn('tech_id', $techIds->all());
    }

    public function findTeamAppointment(Collection $techIds, string $key, array $with = []): ?DirectAppointment
    {
        return $this->teamAppointments($techIds)
            ->with($with)
            ->where(fn($q) => ctype_digit($key)
                ? $q->whereKey((int) $key)->orWhere('book_id', $key)
                : $q->where('book_id', $key))
            ->orderByDesc('id')
            ->first();
    }

    public function teamPayments(Collection $techIds): Builder
    {
        return DirectAppointmentPayment::query()
            ->whereHas('directAppointment', fn($q) => $q->whereIn('tech_id', $techIds->all()));
    }

    public function findTeamPayment(Collection $techIds, int $paymentId): ?DirectAppointmentPayment
    {
        return $this->teamPayments($techIds)->whereKey($paymentId)->first();
    }
}
