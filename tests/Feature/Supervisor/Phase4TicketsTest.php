<?php

namespace Tests\Feature\Supervisor;

use App\Models\SupportTicket;

/** Phase 4 — tickets: creation, isolation, assignment, status transitions, response/resolution times. */
class Phase4TicketsTest extends SupervisorPanelTestCase
{
    private function openTicket($supervisor, array $extra = []): int
    {
        return $this->withToken($this->tokenFor($supervisor))->postJson('/api/supervisor/tickets', array_merge([
            'category' => 'completion', 'priority' => 'high', 'subject' => 'Completion keeps failing',
            'description' => 'APP fails with locked sales order',
        ], $extra))->assertCreated()->json('data.id');
    }

    public function test_supervisor_creates_ticket_linked_to_team_appointment(): void
    {
        [$supervisor, $member] = $this->team();
        $appointment = $this->appointment($member);

        $id = $this->openTicket($supervisor, ['appointment' => $appointment->book_id]);

        $ticket = SupportTicket::findOrFail($id);
        $this->assertSame('open', $ticket->status);
        $this->assertSame($appointment->id, $ticket->direct_appointment_id);
        $this->assertSame($member->id, $ticket->technician_id);
    }

    public function test_cannot_reference_another_teams_appointment(): void
    {
        [$supervisor, , $outsider] = $this->team();
        $appointment = $this->appointment($outsider);

        $this->withToken($this->tokenFor($supervisor))->postJson('/api/supervisor/tickets', [
            'category' => 'other', 'subject' => 's', 'description' => 'd', 'appointment' => (string) $appointment->id,
        ])->assertNotFound();

        $this->assertSame(0, SupportTicket::count());
    }

    public function test_supervisors_only_see_their_own_tickets(): void
    {
        [$supervisor] = $this->team();
        $id = $this->openTicket($supervisor);
        $other = $this->supervisor();

        $this->withToken($this->tokenFor($other))->getJson("/api/supervisor/tickets/{$id}")->assertNotFound();
        $this->withToken($this->tokenFor($other))->getJson('/api/supervisor/tickets')->assertOk()->assertJsonCount(0, 'data.items');
        $this->withToken($this->tokenFor($other))->postJson("/api/supervisor/tickets/{$id}/messages", ['body' => 'x'])->assertNotFound();
    }

    public function test_assignment_rules(): void
    {
        [$supervisor] = $this->team();
        $id = $this->openTicket($supervisor);
        $support = $this->support();
        $otherSupport = $this->support();

        // Supervisors cannot assign (Support routes are Support / super_admin only).
        $this->withToken($this->tokenFor($supervisor))->postJson("/api/support/tickets/{$id}/assign")->assertForbidden();

        // Only Support / super_admin users can be assignees.
        $this->withToken($this->tokenFor($support))->postJson("/api/support/tickets/{$id}/assign", ['user_id' => $supervisor->id])->assertStatus(422);

        $this->withToken($this->tokenFor($support))->postJson("/api/support/tickets/{$id}/assign")
            ->assertOk()->assertJsonPath('data.status', 'assigned')->assertJsonPath('data.assigned_to.id', $support->id);

        // Reassign to a colleague; super_admin can assign too.
        $this->withToken($this->tokenFor($support))->postJson("/api/support/tickets/{$id}/assign", ['user_id' => $otherSupport->id])
            ->assertOk()->assertJsonPath('data.assigned_to.id', $otherSupport->id);
        $this->withToken($this->tokenFor($this->superAdmin()))->postJson("/api/support/tickets/{$id}/assign", ['user_id' => $support->id])->assertOk();
    }

    public function test_status_transitions_and_times(): void
    {
        [$supervisor] = $this->team();
        $id = $this->openTicket($supervisor);
        $support = $this->support();
        $agent = $this->tokenFor($support);

        // open -> in_progress is not allowed (assign first)
        $this->withToken($agent)->postJson("/api/support/tickets/{$id}/status", ['status' => 'in_progress'])
            ->assertStatus(422)->assertJsonPath('ticket_status', 'open');

        $this->travel(10)->minutes();
        // A supervisor's own message is not a "first response".
        $this->withToken($this->tokenFor($supervisor))->postJson("/api/supervisor/tickets/{$id}/messages", ['body' => 'Any news?'])->assertCreated();
        $this->assertNull(SupportTicket::find($id)->first_response_at);

        $this->withToken($agent)->postJson("/api/support/tickets/{$id}/assign")->assertOk();
        $this->withToken($agent)->postJson("/api/support/tickets/{$id}/messages", ['body' => 'Looking into it'])->assertCreated();
        $this->assertSame(10, SupportTicket::find($id)->firstResponseMinutes());

        $this->withToken($agent)->postJson("/api/support/tickets/{$id}/status", ['status' => 'in_progress'])->assertOk();
        // in_progress -> closed is not allowed (resolve first)
        $this->withToken($agent)->postJson("/api/support/tickets/{$id}/status", ['status' => 'closed'])->assertStatus(422);

        $this->travel(50)->minutes();
        $this->withToken($agent)->postJson("/api/support/tickets/{$id}/status", ['status' => 'resolved'])
            ->assertOk()->assertJsonPath('data.resolution_minutes', 60);

        // Supervisor reopens -> resolution clock restarts; then resolve and close.
        $this->withToken($this->tokenFor($supervisor))->postJson("/api/supervisor/tickets/{$id}/reopen")->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->assertNull(SupportTicket::find($id)->resolved_at);
        $this->withToken($agent)->postJson("/api/support/tickets/{$id}/status", ['status' => 'resolved'])->assertOk();
        $this->withToken($this->tokenFor($supervisor))->postJson("/api/supervisor/tickets/{$id}/close")->assertOk()->assertJsonPath('data.status', 'closed');

        // Closed is final.
        $this->withToken($agent)->postJson("/api/support/tickets/{$id}/messages", ['body' => 'late'])->assertStatus(422);
        $this->withToken($agent)->postJson("/api/support/tickets/{$id}/status", ['status' => 'in_progress'])->assertStatus(422);
        $this->withToken($agent)->postJson("/api/support/tickets/{$id}/assign")->assertStatus(422);
    }

    public function test_supervisor_cannot_close_unresolved_ticket(): void
    {
        [$supervisor] = $this->team();
        $id = $this->openTicket($supervisor);

        $this->withToken($this->tokenFor($supervisor))->postJson("/api/supervisor/tickets/{$id}/close")->assertStatus(422);
        $this->withToken($this->tokenFor($supervisor))->postJson("/api/supervisor/tickets/{$id}/reopen")->assertStatus(422);
    }

    public function test_queue_filters_and_metrics(): void
    {
        [$supervisor] = $this->team();
        $a = $this->openTicket($supervisor, ['priority' => 'low']);
        $b = $this->openTicket($supervisor, ['priority' => 'urgent']);
        $support = $this->support();
        $agent = $this->tokenFor($support);

        $this->withToken($agent)->getJson('/api/support/tickets?assigned=unassigned')->assertOk()
            ->assertJsonPath('data.items.0.id', $b); // urgent first

        $this->withToken($agent)->postJson("/api/support/tickets/{$a}/assign")->assertOk();
        $this->withToken($agent)->getJson('/api/support/tickets?assigned=me')->assertOk()->assertJsonCount(1, 'data.items');

        $this->withToken($agent)->getJson('/api/support/tickets/metrics')->assertOk()
            ->assertJsonPath('data.tickets', 2)
            ->assertJsonPath('data.awaiting_first_response', 2);
    }
}
