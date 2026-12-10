<?php

namespace Tests\Feature\Payment;

use App\Models\DirectAppointmentPayment;
use App\Models\User;
use App\Services\Payment\TabbyPaymentSyncService;
use App\Services\Payment\TamaraPaymentSyncService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

/**
 * POST /integration/payments/sync — payment_type is checked against the type saved on
 * direct_appointment_payments, and the saved type decides which gateway is asked.
 */
class PaymentSyncTypeValidationTest extends TestCase
{
    use DatabaseTransactions;

    private function payment(string $type, string $reference, ?string $gatewayId = null): DirectAppointmentPayment
    {
        $appointmentId = DB::table('direct_appointments')->insertGetId([
            'book_id' => 'APP' . random_int(100000, 999999),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DirectAppointmentPayment::create([
            'direct_appointment_id' => $appointmentId,
            'sales_order_id' => 'SO-' . random_int(1000, 9999),
            'book_id' => 'APP-T',
            'price' => 100,
            'status' => 'pending',
            'payment_type' => $type,
            'reference_id' => $reference,
            'payment_id' => $gatewayId,
        ]);
    }

    private function expectSync(string $serviceClass, int $times = 1): void
    {
        $service = Mockery::mock($serviceClass);
        $service->shouldReceive('syncPayment')->times($times)->andReturn(['payment_status' => 'pending']);
        $this->app->instance($serviceClass, $service);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::create(['username' => 'u', 'email' => uniqid() . '@x.test', 'phone' => '05' . random_int(10000000, 99999999), 'type' => 'employee']));
    }

    public function test_payment_type_is_optional_and_the_saved_type_picks_the_gateway(): void
    {
        $this->payment('TABI', 'REF-1', 'tabby-pay-1');
        $this->expectSync(TabbyPaymentSyncService::class);

        $this->postJson('/api/integration/payments/sync', ['reference_id' => 'REF-1'])
            ->assertOk()
            ->assertJsonPath('data.payment_type', 'TABI');
    }

    public function test_matching_payment_type_in_any_spelling_is_accepted(): void
    {
        $this->payment('TABI', 'REF-2', 'tabby-pay-2');
        $this->expectSync(TabbyPaymentSyncService::class, 2);

        $this->postJson('/api/integration/payments/sync', ['payment_type' => 'tabby', 'reference_id' => 'REF-2'])->assertOk();
        $this->postJson('/api/integration/payments/sync', ['payment_type' => 'TABI', 'payment_id' => 'tabby-pay-2'])->assertOk();
    }

    public function test_payment_type_that_differs_from_the_saved_type_is_rejected(): void
    {
        $this->payment('TAMARA', 'REF-3', 'tamara-order-3');
        $this->expectSync(TamaraPaymentSyncService::class, 0);
        $this->expectSync(TabbyPaymentSyncService::class, 0);

        $this->postJson('/api/integration/payments/sync', ['payment_type' => 'TABBY', 'reference_id' => 'REF-3'])
            ->assertStatus(422)
            ->assertJsonPath('saved_payment_type', 'TAMARA')
            ->assertJsonValidationErrors(['payment_type']);
    }

    public function test_unknown_payment_type_is_rejected_against_the_saved_type(): void
    {
        $this->payment('TAMARA', 'REF-4');

        $this->postJson('/api/integration/payments/sync', ['payment_type' => 'BITCOIN', 'reference_id' => 'REF-4'])
            ->assertStatus(422)
            ->assertJsonPath('saved_payment_type', 'TAMARA');
    }

    public function test_saved_type_without_a_gateway_cannot_be_synced(): void
    {
        $this->payment('CASH', 'REF-5');

        $this->postJson('/api/integration/payments/sync', ['reference_id' => 'REF-5'])
            ->assertStatus(422)
            ->assertJsonPath('saved_payment_type', 'CASH');
    }

    public function test_same_reference_on_two_types_needs_payment_type_to_choose(): void
    {
        $this->payment('TABI', 'REF-6');
        $this->payment('TAMARA', 'REF-6');
        $this->expectSync(TamaraPaymentSyncService::class);

        $this->postJson('/api/integration/payments/sync', ['reference_id' => 'REF-6'])->assertStatus(409);

        $this->postJson('/api/integration/payments/sync', ['payment_type' => 'tamara', 'reference_id' => 'REF-6'])
            ->assertOk()
            ->assertJsonPath('data.payment_type', 'TAMARA');
    }

    public function test_no_payment_found_is_404(): void
    {
        $this->postJson('/api/integration/payments/sync', ['payment_type' => 'TAMARA', 'reference_id' => 'NOPE'])->assertNotFound();
    }

    public function test_reference_or_payment_id_is_still_required(): void
    {
        $this->postJson('/api/integration/payments/sync', ['payment_type' => 'TAMARA'])->assertStatus(422);
    }
}
