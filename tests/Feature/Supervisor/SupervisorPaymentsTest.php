<?php

namespace Tests\Feature\Supervisor;

use App\Models\DirectAppointmentPayment;
use App\Models\User;
use App\Services\Payment\TabbyPaymentSyncService;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Feature\Security\SecurityTestCase;

/** Supervisor panel: team payments list / search by reference id / view / sync pending. */
class SupervisorPaymentsTest extends SecurityTestCase
{
    private function payment(User $tech, string $reference, string $status = 'pending', string $type = 'TABI'): DirectAppointmentPayment
    {
        $bookId = 'APP' . random_int(100000, 999999);
        $appointmentId = DB::table('direct_appointments')->insertGetId([
            'book_id' => $bookId, 'tech_id' => $tech->tech_id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DirectAppointmentPayment::create([
            'direct_appointment_id' => $appointmentId,
            'sales_order_id' => 'SO-' . random_int(1000, 9999),
            'book_id' => $bookId,
            'price' => 150,
            'status' => $status,
            'payment_type' => $type,
            'reference_id' => $reference,
            'payment_id' => 'gw-' . $reference,
        ]);
    }

    /** @return array{0: User, 1: User, 2: User} supervisor, team technician, outsider technician */
    private function team(): array
    {
        $supervisor = $this->supervisor();
        $member = $this->tech(['tech_id' => (string) random_int(500000, 599999)]);
        $outsider = $this->tech(['tech_id' => (string) random_int(600000, 699999)]);
        $this->addToTeam($supervisor, $member);

        return [$supervisor, $member, $outsider];
    }

    private function mockSync(int $times, string $newStatus = 'paid'): void
    {
        $service = Mockery::mock(TabbyPaymentSyncService::class);
        $service->shouldReceive('syncPayment')->times($times)->andReturnUsing(function (DirectAppointmentPayment $p) use ($newStatus) {
            $p->update(['status' => $newStatus]);

            return ['payment_status' => $newStatus];
        });
        $this->app->instance(TabbyPaymentSyncService::class, $service);
    }

    public function test_lists_only_team_payments(): void
    {
        [$supervisor, $member, $outsider] = $this->team();
        $this->payment($member, 'REF-TEAM');
        $this->payment($outsider, 'REF-OUT');

        $this->withToken($this->tokenFor($supervisor))->getJson('/api/supervisor/payments')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.reference_id', 'REF-TEAM')
            ->assertJsonPath('data.items.0.can_sync', true);
    }

    public function test_search_by_reference_id(): void
    {
        [$supervisor, $member] = $this->team();
        $this->payment($member, 'REF-AAA111');
        $this->payment($member, 'REF-BBB222');

        $token = $this->tokenFor($supervisor);

        $this->withToken($token)->getJson('/api/supervisor/payments?reference_id=REF-BBB222')
            ->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.reference_id', 'REF-BBB222');

        $this->withToken($token)->getJson('/api/supervisor/payments?search=AAA1')
            ->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.reference_id', 'REF-AAA111');

        $this->withToken($token)->getJson('/api/supervisor/payments?status=pending&search=REF-')
            ->assertOk()->assertJsonCount(2, 'data.items');
    }

    public function test_cannot_find_another_teams_payment_by_reference(): void
    {
        [$supervisor, , $outsider] = $this->team();
        $this->payment($outsider, 'REF-SECRET');

        $this->withToken($this->tokenFor($supervisor))->getJson('/api/supervisor/payments?reference_id=REF-SECRET')
            ->assertOk()->assertJsonCount(0, 'data.items');
    }

    public function test_show_payment_with_appointment(): void
    {
        [$supervisor, $member] = $this->team();
        $payment = $this->payment($member, 'REF-SHOW');

        $this->withToken($this->tokenFor($supervisor))->getJson("/api/supervisor/payments/{$payment->id}")
            ->assertOk()
            ->assertJsonPath('data.reference_id', 'REF-SHOW')
            ->assertJsonPath('data.appointment.book_id', $payment->book_id)
            ->assertJsonCount(1, 'data.appointment.payments');
    }

    public function test_sync_pending_team_payment(): void
    {
        [$supervisor, $member] = $this->team();
        $payment = $this->payment($member, 'REF-SYNC');
        $this->mockSync(1, 'paid');

        $this->withToken($this->tokenFor($supervisor))->postJson("/api/supervisor/payments/{$payment->id}/sync")
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'paid');

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertTrue(DB::table('user_logs')->where('action', 'supervisor_sync_payment')->where('user_id', $supervisor->id)->exists());
    }

    public function test_only_pending_payments_can_be_synced(): void
    {
        [$supervisor, $member] = $this->team();
        $paid = $this->payment($member, 'REF-PAID', 'paid');
        $this->mockSync(0);

        $this->withToken($this->tokenFor($supervisor))->postJson("/api/supervisor/payments/{$paid->id}/sync")
            ->assertStatus(422)
            ->assertJsonPath('payment_status', 'paid');
    }

    public function test_cannot_view_or_sync_another_teams_payment(): void
    {
        [$supervisor, , $outsider] = $this->team();
        $payment = $this->payment($outsider, 'REF-OTHER');
        $this->mockSync(0);

        $token = $this->tokenFor($supervisor);
        $this->withToken($token)->getJson("/api/supervisor/payments/{$payment->id}")->assertNotFound();
        $this->withToken($token)->postJson("/api/supervisor/payments/{$payment->id}/sync")->assertNotFound();
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_non_supervisors_cannot_use_it(): void
    {
        [, $member] = $this->team();
        $payment = $this->payment($member, 'REF-TECH');

        $this->withToken($this->tokenFor($member))->getJson('/api/supervisor/payments')->assertForbidden();
        $this->withToken($this->tokenFor($member))->postJson("/api/supervisor/payments/{$payment->id}/sync")->assertForbidden();
    }
}
