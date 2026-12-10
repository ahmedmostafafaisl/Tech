<?php

namespace Tests\Feature\Supervisor;

use App\Models\DirectAppointmentPayment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/** Fixtures shared by the supervisor-panel phase tests. */
abstract class SupervisorPanelTestCase extends SecurityTestCase
{
    /** @return array{0: User, 1: User, 2: User} supervisor, team technician, technician of another team */
    protected function team(): array
    {
        $supervisor = $this->supervisor();
        $member = $this->tech(['tech_id' => (string) random_int(100000, 499999)]);
        $outsider = $this->tech(['tech_id' => (string) random_int(500000, 899999)]);
        $this->addToTeam($supervisor, $member);
        $this->addToTeam($this->supervisor(), $outsider);

        return [$supervisor, $member, $outsider];
    }

    protected function appointment(User $tech, array $attributes = []): object
    {
        $id = DB::table('direct_appointments')->insertGetId(array_merge([
            'book_id' => 'APP' . random_int(1000000, 9999999),
            'sales_order_id' => 'SO-' . random_int(10000, 99999),
            'tech_id' => $tech->tech_id,
            'customer_phone' => '0501234567',
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));

        return DB::table('direct_appointments')->find($id);
    }

    protected function payment(object $appointment, array $attributes = []): DirectAppointmentPayment
    {
        return DirectAppointmentPayment::create(array_merge([
            'direct_appointment_id' => $appointment->id,
            'sales_order_id' => $appointment->sales_order_id,
            'book_id' => $appointment->book_id,
            'price' => 100,
            'status' => 'pending',
            'payment_type' => 'TABI',
            'reference_id' => 'REF-' . random_int(100000, 999999),
        ], $attributes));
    }
}
