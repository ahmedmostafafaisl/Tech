<?php

namespace Tests\Feature\Supervisor;

use App\Exports\SupervisorTeamKpiExport;
use App\Models\TechnicianStatusChange;
use App\Services\Supervisor\TechnicianStatusService;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

/** Phase 3 — status reasons, temporary suspension/restoration, notes, timeline, KPIs, export, daily summary. */
class Phase3TechnicianManagementTest extends SupervisorPanelTestCase
{
    // ── Status with mandatory reason ──────────────────────────────────────────────

    public function test_status_change_requires_a_reason_and_is_recorded(): void
    {
        [$supervisor, $member] = $this->team();
        $token = $this->tokenFor($supervisor);

        $this->withToken($token)->patchJson("/api/supervisor/technicians/{$member->id}/status", ['status' => 'inactive'])
            ->assertStatus(422)->assertJsonValidationErrors(['reason']);

        $this->withToken($token)->patchJson("/api/supervisor/technicians/{$member->id}/status", ['status' => 'inactive', 'reason' => 'No-show twice'])
            ->assertOk()->assertJsonPath('data.change.reason', 'No-show twice');

        $this->withToken($token)->getJson("/api/supervisor/technicians/{$member->id}/status-history")
            ->assertOk()->assertJsonPath('data.0.from_status', 'active')->assertJsonPath('data.0.to_status', 'inactive');
    }

    public function test_until_is_only_for_deactivation_and_bounded(): void
    {
        [$supervisor, $member] = $this->team();
        $token = $this->tokenFor($supervisor);

        $this->withToken($token)->patchJson("/api/supervisor/technicians/{$member->id}/status", [
            'status' => 'active', 'reason' => 'x x x', 'until' => now()->addDay()->toDateTimeString(),
        ])->assertStatus(422);

        $this->withToken($token)->patchJson("/api/supervisor/technicians/{$member->id}/status", [
            'status' => 'inactive', 'reason' => 'too long', 'until' => now()->addDays(120)->toDateTimeString(),
        ])->assertStatus(422);
    }

    // ── Temporary suspension and restoration ─────────────────────────────────────

    public function test_suspension_ends_and_technician_is_restored(): void
    {
        [$supervisor, $member] = $this->team();
        $techToken = $this->tokenFor($member);

        $this->withToken($this->tokenFor($supervisor))->patchJson("/api/supervisor/technicians/{$member->id}/status", [
            'status' => 'inactive', 'reason' => 'Two days off', 'until' => now()->addDays(2)->toDateTimeString(),
        ])->assertOk();

        $this->assertSame('inactive', $member->fresh()->status);
        $this->withToken($techToken)->getJson('/api/user')->assertUnauthorized(); // suspended -> signed out

        $this->travel(1)->days();
        $this->assertSame(0, TechnicianStatusService::restoreDue());
        $this->assertSame('inactive', $member->fresh()->status);

        $this->travel(2)->days();
        $this->artisan('supervisors:restore-suspensions')->assertSuccessful();

        $this->assertSame('active', $member->fresh()->status);
        $this->assertNotNull(TechnicianStatusChange::whereNotNull('suspended_until')->where('technician_id', $member->id)->value('restored_at'));
        $this->assertSame(0, TechnicianStatusService::restoreDue(), 'restoring twice is impossible');
        $this->withToken($techToken)->getJson('/api/user')->assertUnauthorized(); // old tokens never come back
    }

    public function test_a_later_status_change_cancels_the_restore(): void
    {
        [$supervisor, $member] = $this->team();

        $this->withToken($this->tokenFor($supervisor))->patchJson("/api/supervisor/technicians/{$member->id}/status", [
            'status' => 'inactive', 'reason' => 'Suspended', 'until' => now()->addDay()->toDateTimeString(),
        ])->assertOk();

        // An admin then deactivates permanently through the users API (re-saving inactive changes nothing,
        // so activate + deactivate — two changes by someone else).
        $admin = $this->superAdmin();
        $this->withToken($this->tokenFor($admin))->postJson("/api/users/{$member->id}/status", ['status' => 'active'])->assertOk();
        $this->withToken($this->tokenFor($admin))->postJson("/api/users/{$member->id}/status", ['status' => 'inactive'])->assertOk();

        $this->travel(2)->days();
        $this->assertSame(0, TechnicianStatusService::restoreDue());
        $this->assertSame('inactive', $member->fresh()->status);
        $this->assertNotNull(TechnicianStatusChange::whereNotNull('suspended_until')->where('technician_id', $member->id)->value('cancelled_at'));
    }

    public function test_due_suspension_is_restored_at_sign_in_without_the_scheduler(): void
    {
        [$supervisor, $member] = $this->team();

        $this->withToken($this->tokenFor($supervisor))->patchJson("/api/supervisor/technicians/{$member->id}/status", [
            'status' => 'inactive', 'reason' => 'Short break', 'until' => now()->addHour()->toDateTimeString(),
        ])->assertOk();

        $this->travel(2)->hours();

        $this->assertNotNull(app(\App\Repositories\User\UserRepository::class)->findByPhone($member->phone));
        $this->assertSame('active', $member->fresh()->status);
    }

    // ── Notes ─────────────────────────────────────────────────────────────────────

    public function test_notes_visibility_author_support_and_super_admin_only(): void
    {
        [$supervisor, $member] = $this->team();
        $this->withToken($this->tokenFor($supervisor))->postJson("/api/supervisor/technicians/{$member->id}/notes", ['body' => 'Late twice this week'])->assertCreated();

        // The technician moves to another supervisor's team: that supervisor does not see the note.
        $newSupervisor = $this->supervisor();
        DB::table('supervisor_technicians')->where('technician_id', $member->id)->update(['supervisor_id' => $newSupervisor->id]);
        $this->withToken($this->tokenFor($newSupervisor))->getJson("/api/supervisor/technicians/{$member->id}/notes")
            ->assertOk()->assertJsonCount(0, 'data');

        foreach ([$this->support(), $this->superAdmin()] as $reader) {
            $this->withToken($this->tokenFor($reader))->getJson("/api/support/technicians/{$member->id}/supervisor-notes")
                ->assertOk()->assertJsonPath('data.0.body', 'Late twice this week');
        }
    }

    public function test_only_the_author_edits_or_deletes(): void
    {
        [$supervisor, $member] = $this->team();
        $noteId = $this->withToken($this->tokenFor($supervisor))->postJson("/api/supervisor/technicians/{$member->id}/notes", ['body' => 'v1'])->json('data.id');

        $coSupervisor = $this->supervisor();
        $this->withToken($this->tokenFor($coSupervisor))->putJson("/api/supervisor/technicians/{$member->id}/notes/{$noteId}", ['body' => 'hacked'])->assertNotFound();

        $this->withToken($this->tokenFor($supervisor))->putJson("/api/supervisor/technicians/{$member->id}/notes/{$noteId}", ['body' => 'v2'])->assertOk();
        $this->withToken($this->tokenFor($supervisor))->deleteJson("/api/supervisor/technicians/{$member->id}/notes/{$noteId}")->assertOk();
        $this->assertDatabaseMissing('supervisor_technician_notes', ['id' => $noteId]);
    }

    // ── Timeline ──────────────────────────────────────────────────────────────────

    public function test_timeline_merges_activity_without_payloads(): void
    {
        [$supervisor, $member] = $this->team();
        $member->createToken('app');
        $appointment = $this->appointment($member, ['dy_body' => '{"secret":"payload-xyz"}']);
        $this->payment($appointment, ['status' => 'paid']);
        TechnicianStatusChange::create(['technician_id' => $member->id, 'changed_by' => $supervisor->id,
            'from_status' => 'inactive', 'to_status' => 'active', 'reason' => 'Back from leave']);

        $response = $this->withToken($this->tokenFor($supervisor))->getJson("/api/supervisor/technicians/{$member->id}/timeline")->assertOk();
        $types = array_unique(array_column($response->json('data.events'), 'type'));

        foreach (['sign_in', 'appointment', 'payment', 'status_change'] as $type) {
            $this->assertContains($type, $types);
        }
        $this->assertStringNotContainsString('payload-xyz', $response->getContent());
    }

    // ── KPIs ──────────────────────────────────────────────────────────────────────

    public function test_kpi_calculation_follows_the_approved_rules(): void
    {
        [$supervisor, $member, $outsider] = $this->team();
        $created = now()->subDay()->setTime(10, 0);

        $done1 = $this->appointment($member, ['created_at' => $created, 'complete_v2_calling' => 'done:' . $created->copy()->addMinutes(30)->format('Y-m-d H:i:s')]);
        $done2 = $this->appointment($member, ['created_at' => $created, 'complete_v2_calling' => 'done:' . $created->copy()->addMinutes(90)->format('Y-m-d H:i:s')]);
        $failed = $this->appointment($member, ['created_at' => $created, 'complete_v2_calling' => 'failed:' . $created->format('Y-m-d H:i:s')]);
        $this->appointment($member, ['created_at' => $created]);                                       // open
        $this->appointment($member, ['created_at' => $created, 'status' => 'Cancelled']);              // excluded
        $this->appointment($outsider, ['created_at' => $created, 'complete_v2_calling' => 'done:' . $created->format('Y-m-d H:i:s')]); // other team

        $this->payment($done1, ['status' => 'paid', 'payment_type' => 'TABI', 'price' => 100]);
        $this->payment($done2, ['status' => 'paid', 'payment_type' => 'CASH', 'price' => 50]);
        $this->payment($done2, ['status' => 'failed', 'payment_type' => 'TAMARA', 'price' => 50]);
        $this->payment($failed, ['status' => 'pending', 'payment_type' => 'TAMARA', 'price' => 70]); // not counted in rate
        DB::table('user_logs')->insert(['action' => 'supervisor_retry_completion', 'body' => json_encode(['appointment_id' => $failed->id]),
            'user_id' => $supervisor->id, 'action_date' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $team = $this->withToken($this->tokenFor($supervisor))->getJson('/api/supervisor/kpis')->assertOk()->json('data.team');

        $this->assertSame(4, $team['appointments']);
        $this->assertSame(2, $team['completed']);
        $this->assertEquals(50.0, $team['completion_rate']);
        $this->assertSame(1, $team['failed_completions']);
        $this->assertSame(1, $team['retries']);
        $this->assertEquals(50.0, $team['payment_failure_rate']);   // TABI paid 1, TAMARA failed 1; CASH not a gateway
        $this->assertEquals(['CASH' => 50.0, 'TABI' => 100.0], $team['collections']);
        $this->assertEquals(150.0, $team['collections_total']);
        $this->assertSame(60, $team['avg_creation_to_completion_minutes']); // (30 + 90) / 2
    }

    public function test_kpis_with_no_data_return_nulls_not_errors(): void
    {
        [$supervisor] = $this->team();

        $this->withToken($this->tokenFor($supervisor))->getJson('/api/supervisor/kpis')->assertOk()
            ->assertJsonPath('data.team.appointments', 0)
            ->assertJsonPath('data.team.completion_rate', null)
            ->assertJsonPath('data.team.payment_failure_rate', null);
    }

    // ── Export ────────────────────────────────────────────────────────────────────

    public function test_excel_export_contains_only_the_team(): void
    {
        Excel::fake();
        [$supervisor, $member, $outsider] = $this->team();
        $this->appointment($member);
        $this->appointment($outsider);

        $this->withToken($this->tokenFor($supervisor))->get('/api/supervisor/kpis/export')->assertOk();

        Excel::assertDownloaded('team-kpis-' . now('Asia/Riyadh')->subDays(29)->toDateString() . '-' . now('Asia/Riyadh')->toDateString() . '.xlsx',
            function (SupervisorTeamKpiExport $export) use ($member, $outsider) {
                $rows = $export->array();
                $names = array_column($rows, 0);

                return in_array($member->username, $names, true)
                    && ! in_array($outsider->username, $names, true)
                    && end($names) === 'TEAM TOTAL'
                    && count($rows) === 2;
            });

        $this->assertTrue(DB::table('user_logs')->where('action', 'supervisor_export_kpis')->exists());
    }

    // ── Daily summary ─────────────────────────────────────────────────────────────

    public function test_daily_summary_and_its_notification_once_per_day(): void
    {
        [$supervisor, $member] = $this->team();
        $this->appointment($member, ['complete_v2_calling' => 'done:' . now()->format('Y-m-d H:i:s')]);

        $this->withToken($this->tokenFor($supervisor))->getJson('/api/supervisor/daily-summary')
            ->assertOk()->assertJsonPath('data.team.appointments', 1)->assertJsonPath('data.team.completed', 1);

        $this->artisan('supervisors:daily-summary')->assertSuccessful();
        $this->artisan('supervisors:daily-summary')->assertSuccessful();

        $this->assertSame(1, DB::table('supervisor_notifications')->where('supervisor_id', $supervisor->id)->where('type', 'daily_summary')->count());
    }
}
