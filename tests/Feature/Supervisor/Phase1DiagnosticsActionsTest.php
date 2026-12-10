<?php

namespace Tests\Feature\Supervisor;

use App\Jobs\SendInvoiceWhatsAppMessageJob;
use App\Models\Setting;
use App\Services\Direct_appointment\DirectAppointmentService;
use App\Services\Dynamics\DynamicsAttachmentPayloadService;
use App\Services\Payment\PaymentCompletionDispatcher;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Mockery;

/**
 * Phase 1 — diagnostics and safe actions. The eligibility check is the REAL PaymentCompletionDispatcher::preCheck
 * (including the real cooldown); only its DY365 reads and stock/item validations are stubbed.
 */
class Phase1DiagnosticsActionsTest extends SupervisorPanelTestCase
{
    private $sender;

    protected function setUp(): void
    {
        parent::setUp();

        // Real preCheck, no DY365: required amount 0, validations pass.
        $checker = Mockery::mock(\App\Services\CheckCompleteStatus\CheckCompleteService::class);
        $checker->shouldReceive('checkPayments')->andReturn(['ok' => true]);
        $dispatcher = Mockery::mock(PaymentCompletionDispatcher::class, [$checker])->makePartial()->shouldAllowMockingProtectedMethods();
        $dispatcher->shouldReceive('getAppointmentDataFromDynamics')->andReturn(['required_amount' => 0, 'PaidAmount' => 0, 'used_balance' => 0]);
        $dispatcher->shouldReceive('validateInstallmentStatusItems')->andReturn(null);
        $dispatcher->shouldReceive('validateStockAvailability')->andReturn(null);
        $dispatcher->shouldReceive('validateItemExclusivity')->andReturn(null);
        $dispatcher->shouldReceive('buildSalesLinesSerial')->andReturn([]);
        $this->app->instance(PaymentCompletionDispatcher::class, $dispatcher);

        $this->sender = Mockery::mock(DirectAppointmentService::class);
        $this->app->instance(DirectAppointmentService::class, $this->sender);

        Setting::updateOrCreate(['key' => 'appointment_cooldown_minutes'], ['value' => '15']);
    }

    private function activeCooldownFor($tech): void
    {
        // The technician sent another appointment 2 minutes ago -> cooldown active for 13 more minutes.
        $this->appointment($tech, ['complete_v2_calling' => 'done:' . now()->subMinutes(2)->format('Y-m-d H:i:s')]);
    }

    public function test_diagnostics_shows_state_reason_payments_and_retry_option(): void
    {
        [$supervisor, $member] = $this->team();
        $appointment = $this->appointment($member, [
            'complete_v2_calling' => 'failed:2026-12-10 09:00:00',
            'dy_response' => json_encode(['Message' => 'Sales order is locked', 'Customer' => ['Phone' => '0555']]),
        ]);
        $this->payment($appointment, ['status' => 'failed', 'verification_note' => 'Declined by gateway (05)']);

        $response = $this->withToken($this->tokenFor($supervisor))->getJson("/api/supervisor/direct-appointments/{$appointment->book_id}/diagnostics")
            ->assertOk()
            ->assertJsonPath('data.completion.state', 'failed')
            ->assertJsonPath('data.completion.failure_reason', 'Sales order is locked')
            ->assertJsonPath('data.eligibility.eligible', true)
            ->assertJsonPath('data.completion.can_retry', true)
            ->assertJsonPath('data.payments.0.failure_reason', 'Declined by gateway (05)');

        $this->assertStringNotContainsString('0555', $response->getContent(), 'raw DY365 payload must not be exposed');
    }

    public function test_cooldown_shows_reason_without_time(): void
    {
        [$supervisor, $member] = $this->team();
        $this->activeCooldownFor($member);
        $appointment = $this->appointment($member, ['complete_v2_calling' => 'failed:2026-12-10 09:00:00']);

        $response = $this->withToken($this->tokenFor($supervisor))->getJson("/api/supervisor/direct-appointments/{$appointment->id}/diagnostics")
            ->assertOk()
            ->assertJsonPath('data.eligibility.eligible', false)
            ->assertJsonPath('data.eligibility.reason', 'waiting_period_active')
            ->assertJsonPath('data.completion.can_retry', false);

        $body = $response->getContent();
        $this->assertStringNotContainsString('timer', $body);
        $this->assertStringNotContainsString('cooldown', strtolower($body));
        $this->assertArrayNotHasKey('remaining', $response->json('data.eligibility'));
    }

    public function test_retry_of_a_technical_failure_sends_once_and_is_audited(): void
    {
        [$supervisor, $member] = $this->team();
        $appointment = $this->appointment($member, ['complete_v2_calling' => 'exception:2026-12-10 09:00:00']);
        $this->sender->shouldReceive('sendForCompletion')->once()->with($appointment->book_id, $appointment->sales_order_id)
            ->andReturn(['status' => true, 'message' => 'Appointment sent for completion successfully.']);

        $this->withToken($this->tokenFor($supervisor))->postJson("/api/supervisor/direct-appointments/{$appointment->id}/retry-completion")
            ->assertOk()->assertJsonPath('status', true);

        $this->assertTrue(DB::table('user_logs')->where('action', 'supervisor_retry_completion')->where('user_id', $supervisor->id)->exists());
    }

    /** @dataProvider notRetryable */
    public function test_invalid_retries_are_refused_without_sending(?string $marker, string $state): void
    {
        [$supervisor, $member] = $this->team();
        $marker = $marker === 'running:NOW' ? 'running:' . now()->format('Y-m-d H:i:s') : $marker;
        $appointment = $this->appointment($member, ['complete_v2_calling' => $marker]);
        $this->sender->shouldNotReceive('sendForCompletion');

        $this->withToken($this->tokenFor($supervisor))->postJson("/api/supervisor/direct-appointments/{$appointment->id}/retry-completion")
            ->assertStatus(422)
            ->assertJsonPath('completion_state', $state);
    }

    public static function notRetryable(): array
    {
        return [
            'blocked (validation)' => ['blocked:2026-12-10 09:00:00', 'blocked'],
            'done'                 => ['done:2026-12-10 09:00:00', 'done'],
            'stopped'              => ['stopped:2026-12-10 09:00:00', 'stopped'],
            'never sent'           => [null, 'not_sent'],
            'running'              => ['running:NOW', 'running'],
        ];
    }

    public function test_retry_cannot_bypass_cooldown(): void
    {
        [$supervisor, $member] = $this->team();
        $this->activeCooldownFor($member);
        $appointment = $this->appointment($member, ['complete_v2_calling' => 'failed:2026-12-10 09:00:00']);
        $this->sender->shouldNotReceive('sendForCompletion');

        $response = $this->withToken($this->tokenFor($supervisor))->postJson("/api/supervisor/direct-appointments/{$appointment->id}/retry-completion")
            ->assertStatus(422)
            ->assertJsonPath('eligibility.reason', 'waiting_period_active');

        $this->assertStringNotContainsString('timer', $response->getContent());
        $this->assertSame('failed:2026-12-10 09:00:00', DB::table('direct_appointments')->where('id', $appointment->id)->value('complete_v2_calling'));
    }

    public function test_resend_invoice_goes_only_to_the_appointments_customer_phone(): void
    {
        Bus::fake([SendInvoiceWhatsAppMessageJob::class]);
        [$supervisor, $member] = $this->team();
        $appointment = $this->appointment($member, ['customer_phone' => '0509998887']);

        $this->withToken($this->tokenFor($supervisor))
            ->postJson("/api/supervisor/direct-appointments/{$appointment->id}/resend-invoice", ['phone' => '0500000000'])
            ->assertStatus(202);

        Bus::assertDispatched(SendInvoiceWhatsAppMessageJob::class, function ($job) {
            $props = json_encode((array) $job);

            return str_contains($props, '0509998887') && ! str_contains($props, '0500000000');
        });
        $this->assertTrue(DB::table('user_logs')->where('action', 'supervisor_resend_invoice')->exists());
    }

    public function test_resend_attachments_never_rebuilds(): void
    {
        [$supervisor, $member] = $this->team();
        $appointment = $this->appointment($member, ['dy_attachment_status' => 'failed']);

        $attachments = Mockery::mock(DynamicsAttachmentPayloadService::class);
        $attachments->shouldReceive('resendByAppointment')->once()->andReturn([]);
        $attachments->shouldNotReceive('rebuildAndQueueFromCompleteForm');
        $this->app->instance(DynamicsAttachmentPayloadService::class, $attachments);

        $this->withToken($this->tokenFor($supervisor))
            ->postJson("/api/supervisor/direct-appointments/{$appointment->id}/resend-attachments", ['rebuild' => true])
            ->assertOk();
    }

    public function test_resend_attachments_refused_while_sending(): void
    {
        [$supervisor, $member] = $this->team();
        $appointment = $this->appointment($member, ['dy_attachment_status' => 'sending']);

        $this->withToken($this->tokenFor($supervisor))
            ->postJson("/api/supervisor/direct-appointments/{$appointment->id}/resend-attachments")
            ->assertStatus(409);
    }
}
