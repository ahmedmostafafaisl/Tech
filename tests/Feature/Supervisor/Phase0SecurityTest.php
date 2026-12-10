<?php

namespace Tests\Feature\Supervisor;

use App\Models\SupervisorTechnicianNote;
use App\Models\User;
use App\Services\Supervisor\SupervisorAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/** Phase 0 — team isolation, role boundaries, no payment modification, audit scrubbing, rate limiting. */
class Phase0SecurityTest extends SupervisorPanelTestCase
{
    public function test_supervisor_reaches_own_team_technician(): void
    {
        [$supervisor, $member] = $this->team();
        $token = $this->tokenFor($supervisor);

        $this->withToken($token)->getJson("/api/supervisor/technicians/{$member->id}/timeline")->assertOk();
        $this->withToken($token)->getJson("/api/supervisor/technicians/{$member->id}/notes")->assertOk();
        $this->withToken($token)->getJson("/api/supervisor/kpis?technician_id={$member->id}")->assertOk();
    }

    public function test_every_technician_scoped_endpoint_refuses_another_team(): void
    {
        [$supervisor, , $outsider] = $this->team();
        $token = $this->tokenFor($supervisor);
        $id = $outsider->id;

        $this->withToken($token)->getJson("/api/supervisor/technicians/{$id}/timeline")->assertNotFound();
        $this->withToken($token)->getJson("/api/supervisor/technicians/{$id}/notes")->assertNotFound();
        $this->withToken($token)->postJson("/api/supervisor/technicians/{$id}/notes", ['body' => 'x'])->assertNotFound();
        $this->withToken($token)->getJson("/api/supervisor/technicians/{$id}/status-history")->assertNotFound();
        $this->withToken($token)->patchJson("/api/supervisor/technicians/{$id}/status", ['status' => 'inactive', 'reason' => 'nope'])->assertNotFound();
        $this->withToken($token)->getJson("/api/supervisor/kpis?technician_id={$id}")->assertNotFound();
        $this->withToken($token)->getJson("/api/supervisor/payments?technician_id={$id}")->assertNotFound();
        $this->withToken($token)->getJson("/api/supervisor/direct-appointments?technician_id={$id}")->assertNotFound();
        $this->withToken($token)->postJson('/api/supervisor/tickets', [
            'category' => 'other', 'subject' => 's', 'description' => 'd', 'technician_id' => $id,
        ])->assertNotFound();

        $this->assertSame('active', $outsider->fresh()->status);
        $this->assertSame(0, SupervisorTechnicianNote::where('technician_id', $id)->count());
    }

    public function test_every_appointment_scoped_endpoint_refuses_another_team(): void
    {
        [$supervisor, , $outsider] = $this->team();
        $appointment = $this->appointment($outsider, ['complete_v2_calling' => 'failed:2026-12-01 10:00:00']);
        $payment = $this->payment($appointment);
        $token = $this->tokenFor($supervisor);

        foreach (['', '/diagnostics'] as $suffix) {
            $this->withToken($token)->getJson("/api/supervisor/direct-appointments/{$appointment->id}{$suffix}")->assertNotFound();
        }
        foreach (['retry-completion', 'resend-attachments', 'resend-invoice'] as $action) {
            $this->withToken($token)->postJson("/api/supervisor/direct-appointments/{$appointment->book_id}/{$action}")->assertNotFound();
        }
        $this->withToken($token)->getJson("/api/supervisor/payments/{$payment->id}")->assertNotFound();
        $this->withToken($token)->postJson("/api/supervisor/payments/{$payment->id}/sync")->assertNotFound();
    }

    public function test_other_roles_cannot_use_the_supervisor_panel(): void
    {
        [, $member] = $this->team();

        foreach ([$member, $this->support(), $this->admin()] as $user) {
            $token = $this->tokenFor($user);
            $this->withToken($token)->getJson('/api/supervisor/needs-attention')->assertForbidden();
            $this->withToken($token)->getJson('/api/supervisor/kpis')->assertForbidden();
            $this->withToken($token)->getJson('/api/supervisor/tickets')->assertForbidden();
        }
    }

    public function test_supervisor_cannot_use_support_or_user_management_endpoints(): void
    {
        [$supervisor, $member] = $this->team();
        $appointment = $this->appointment($member);
        $payment = $this->payment($appointment);
        $token = $this->tokenFor($supervisor);

        // Payment modification / manual paid / delete (Support endpoints)
        $this->withToken($token)->putJson("/api/support/payments/{$payment->id}", ['status' => 'paid', 'price' => 1])->assertForbidden();
        $this->withToken($token)->postJson("/api/support/direct-appointments/{$appointment->id}/payments", ['price' => 1])->assertForbidden();
        $this->withToken($token)->deleteJson("/api/support/direct-appointments/{$appointment->id}")->assertForbidden();
        $this->withToken($token)->postJson("/api/support/direct-appointments/{$appointment->id}/unblock")->assertForbidden();
        // Tickets queue / assignment
        $this->withToken($token)->getJson('/api/support/tickets')->assertForbidden();
        // Users, roles, permissions
        $this->withToken($token)->postJson('/api/users', ['username' => 'x', 'role' => 'supervisor'])->assertForbidden();
        $this->withToken($token)->postJson('/api/admin/roles', ['name' => 'x'])->assertForbidden();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertEquals(100, (float) $payment->fresh()->price);
    }

    public function test_supervisor_routes_offer_no_way_to_modify_payments(): void
    {
        $paymentRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn($r) => str_starts_with($r->uri(), 'api/supervisor/payments'));

        foreach ($paymentRoutes as $route) {
            $methods = array_diff($route->methods(), ['HEAD']);
            $this->assertTrue(
                $methods === ['GET'] || ($methods === ['POST'] && str_ends_with($route->uri(), '/sync')),
                "Unexpected payment route: {$route->uri()} " . implode(',', $methods)
            );
        }

        $this->assertNotEmpty($paymentRoutes);
    }

    public function test_audit_never_stores_secrets(): void
    {
        $clean = SupervisorAudit::scrub([
            'technician_id' => 5, 'otp' => '1234', 'latest_otp' => '9999', 'password' => 'x', 'fcm_token' => 't',
            'nested' => ['pin_code' => '1111', 'ok' => 1],
        ]);

        $this->assertSame(['technician_id' => 5, 'nested' => ['ok' => 1]], $clean);
    }

    public function test_sensitive_actions_are_audited(): void
    {
        [$supervisor, $member] = $this->team();
        $token = $this->tokenFor($supervisor);

        $this->withToken($token)->patchJson("/api/supervisor/technicians/{$member->id}/status", ['status' => 'inactive', 'reason' => 'Left early'])->assertOk();
        $this->withToken($token)->postJson("/api/supervisor/technicians/{$member->id}/notes", ['body' => 'Needs training'])->assertCreated();

        foreach (['supervisor_update_technician_status', 'supervisor_add_note'] as $action) {
            $this->assertTrue(DB::table('user_logs')->where('action', $action)->where('user_id', $supervisor->id)->exists(), $action);
        }
    }

    public function test_actions_are_rate_limited(): void
    {
        [$supervisor] = $this->team();
        $token = $this->tokenFor($supervisor);

        for ($i = 0; $i < 20; $i++) {
            $this->withToken($token)->putJson('/api/supervisor/device', ['fcm_token' => "t{$i}"])->assertOk();
        }

        $this->withToken($token)->putJson('/api/supervisor/device', ['fcm_token' => 'over'])->assertStatus(429);
    }

    public function test_otp_values_are_never_in_new_endpoints(): void
    {
        [$supervisor, $member] = $this->team();
        $member->forceFill(['otp' => '5531', 'otp_expires_at' => now()->addMinutes(5)])->save();
        $token = $this->tokenFor($supervisor);

        foreach (["/api/supervisor/technicians/{$member->id}/timeline", '/api/supervisor/needs-attention', '/api/supervisor/kpis'] as $url) {
            $this->assertStringNotContainsString('5531', $this->withToken($token)->getJson($url)->assertOk()->getContent(), $url);
        }
    }
}
