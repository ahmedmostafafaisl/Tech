<?php

namespace Tests\Feature\Supervisor;

use App\Models\CompleteIssue;
use App\Models\Setting;
use App\Models\SupervisorNotification;
use App\Notifications\SupervisorAlertPush;
use App\Services\Supervisor\SupervisorNotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/** Phase 2 — Needs Attention list, thresholds, notifications with deduplication. */
class Phase2MonitoringTest extends SupervisorPanelTestCase
{
    private function types(array $items): array
    {
        return array_column($items, 'type');
    }

    public function test_detects_each_issue_type_and_orders_by_urgency(): void
    {
        [$supervisor, $member] = $this->team();
        $member->forceFill(['dy_status' => 'Inactive'])->save(); // app says active -> status mismatch

        $this->appointment($member, ['complete_v2_calling' => 'failed:' . now()->subHour()->format('Y-m-d H:i:s')]);
        $this->appointment($member, ['complete_v2_calling' => 'running:' . now()->subMinutes(40)->format('Y-m-d H:i:s')]);
        $mismatch = $this->appointment($member);
        CompleteIssue::create(['appointment_id' => $mismatch->id, 'book_id' => $mismatch->book_id, 'sales_order_id' => $mismatch->sales_order_id,
            'required_amount' => 719.09, 'calculated_amount' => 719.10]);
        $pending = $this->payment($this->appointment($member));
        DB::table('direct_appointment_payments')->where('id', $pending->id)->update(['created_at' => now()->subHours(2)]);
        DB::table('transfer_orders')->insert(['transfer_id' => 'TR-1', 'tech_id' => $member->id, 'status' => 'Created',
            'technician_status' => 'Drafted', 'date' => now()->subDays(5), 'created_at' => now()->subDays(5), 'updated_at' => now()]);

        $items = $this->withToken($this->tokenFor($supervisor))->getJson('/api/supervisor/needs-attention')->assertOk()->json('data.items');

        $this->assertSame(
            ['failed_completion', 'stuck_completion', 'amount_mismatch', 'pending_payment', 'status_mismatch', 'transfer_pending'],
            $this->types($items)
        );
        $this->assertArrayNotHasKey('dedup_key', $items[0]);
    }

    public function test_thresholds_are_configurable(): void
    {
        [$supervisor, $member] = $this->team();
        $payment = $this->payment($this->appointment($member));
        DB::table('direct_appointment_payments')->where('id', $payment->id)->update(['created_at' => now()->subMinutes(20)]);
        $token = $this->tokenFor($supervisor);

        $this->assertSame([], $this->types($this->withToken($token)->getJson('/api/supervisor/needs-attention?type=pending_payment')->json('data.items')));

        $this->withToken($this->tokenFor($this->support()))
            ->putJson('/api/support/supervisors/alert-settings', ['supervisor_alert_pending_payment_minutes' => 10])
            ->assertOk()->assertJsonPath('data.supervisor_alert_pending_payment_minutes', 10);

        $this->assertSame(['pending_payment'], $this->types($this->withToken($token)->getJson('/api/supervisor/needs-attention?type=pending_payment')->json('data.items')));
    }

    public function test_supervisors_cannot_change_thresholds(): void
    {
        [$supervisor] = $this->team();

        $this->withToken($this->tokenFor($supervisor))
            ->putJson('/api/support/supervisors/alert-settings', ['supervisor_alert_pending_payment_minutes' => 5])
            ->assertForbidden();
    }

    public function test_no_login_detection_uses_todays_local_appointments(): void
    {
        $this->travelTo(now('Asia/Riyadh')->setTime(13, 0)->utc());
        [$supervisor, $member] = $this->team();
        $loggedIn = $this->tech(['tech_id' => (string) random_int(900000, 999999)]);
        $this->addToTeam($supervisor, $loggedIn);

        $customer = $this->makeUser('customer');
        foreach ([$member, $loggedIn] as $tech) {
            DB::table('appointments')->insert(['technician_id' => $tech->id, 'customer_id' => $customer->id, 'status' => 'Scheduled',
                'appointment_date' => now('Asia/Riyadh')->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $loggedIn->createToken('app');

        $items = $this->withToken($this->tokenFor($supervisor))->getJson('/api/supervisor/needs-attention?type=no_login')->assertOk()->json('data.items');

        // The supervisor's own token is irrelevant; only $member has not signed in today.
        $this->assertCount(1, $items);
        $this->assertSame($member->id, $items[0]['technician']['id']);
    }

    public function test_other_teams_issues_are_not_listed(): void
    {
        [$supervisor, , $outsider] = $this->team();
        $this->appointment($outsider, ['complete_v2_calling' => 'failed:' . now()->format('Y-m-d H:i:s')]);

        $this->withToken($this->tokenFor($supervisor))->getJson('/api/supervisor/needs-attention')
            ->assertOk()->assertJsonPath('data.counts.total', 0);
    }

    public function test_scan_notifies_and_pushes_each_failure_only_once(): void
    {
        Notification::fake();
        [$supervisor, $member] = $this->team();
        $supervisor->forceFill(['fcm_token' => 'device-1'])->save();
        $appointment = $this->appointment($member, ['complete_v2_calling' => 'failed:2026-12-10 08:00:00']);
        $service = app(SupervisorNotificationService::class);

        $this->assertSame(1, $service->scan($supervisor->fresh()));
        $this->assertSame(0, $service->scan($supervisor->fresh()), 'second scan must not duplicate');
        $this->artisan('supervisors:scan-alerts')->assertSuccessful();

        $this->assertSame(1, SupervisorNotification::where('supervisor_id', $supervisor->id)->count());
        Notification::assertSentToTimes($supervisor, SupervisorAlertPush::class, 1);

        // A NEW failure of the same appointment (new marker time) is a new occurrence.
        DB::table('direct_appointments')->where('id', $appointment->id)->update(['complete_v2_calling' => 'failed:2026-12-10 09:30:00']);
        $this->assertSame(1, $service->scan($supervisor->fresh()));
        $this->assertSame(2, SupervisorNotification::where('supervisor_id', $supervisor->id)->count());
    }

    public function test_only_relevant_failures_are_pushed(): void
    {
        Notification::fake();
        [$supervisor, $member] = $this->team();
        $payment = $this->payment($this->appointment($member));
        DB::table('direct_appointment_payments')->where('id', $payment->id)->update(['created_at' => now()->subHours(3)]);

        $this->assertSame(0, app(SupervisorNotificationService::class)->scan($supervisor));
        Notification::assertNothingSent();
    }

    public function test_notification_list_read_and_ownership(): void
    {
        [$supervisor, $member] = $this->team();
        $other = $this->supervisor();
        $this->appointment($member, ['complete_v2_calling' => 'exception:2026-12-10 08:00:00']);
        app(SupervisorNotificationService::class)->scan($supervisor);
        $id = SupervisorNotification::where('supervisor_id', $supervisor->id)->value('id');
        $token = $this->tokenFor($supervisor);

        $this->withToken($token)->getJson('/api/supervisor/notifications?unread=1')->assertOk()->assertJsonPath('data.unread_count', 1);
        $this->withToken($this->tokenFor($other))->postJson("/api/supervisor/notifications/{$id}/read")->assertNotFound();
        $this->withToken($token)->postJson("/api/supervisor/notifications/{$id}/read")->assertOk();
        $this->withToken($token)->getJson('/api/supervisor/notifications')->assertJsonPath('data.unread_count', 0);
    }

    public function test_device_registration(): void
    {
        [$supervisor] = $this->team();

        $this->withToken($this->tokenFor($supervisor))->putJson('/api/supervisor/device', ['fcm_token' => 'abc'])->assertOk();
        $this->assertSame('abc', $supervisor->fresh()->fcm_token);
    }
}
