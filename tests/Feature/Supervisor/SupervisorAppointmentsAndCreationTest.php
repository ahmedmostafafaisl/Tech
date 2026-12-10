<?php

namespace Tests\Feature\Supervisor;

use App\Models\SupervisorTechnician;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * - GET /api/supervisor/direct-appointments returns appointment columns only (no relations).
 * - GET /api/supervisor/direct-appointments/{id|book_id} returns one team appointment with payments and lines.
 * - POST /api/support/supervisors/with-team creates a supervisor and its team, all or nothing (super_admin).
 */
class SupervisorAppointmentsAndCreationTest extends SecurityTestCase
{
    private function appointment(User $tech): int
    {
        $id = DB::table('direct_appointments')->insertGetId([
            'book_id' => 'APP' . random_int(100000, 999999), 'tech_id' => $tech->tech_id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('direct_appointment_payments')->insert([
            'direct_appointment_id' => $id, 'sales_order_id' => 'SO-1', 'price' => 50, 'status' => 'pending',
            'payment_type' => 'TABI', 'reference_id' => 'R-' . $id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('direct_appointment_lines')->insert(['direct_appointment_id' => $id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function teamWithTech(): array
    {
        $supervisor = $this->supervisor();
        $tech = $this->tech(['tech_id' => (string) random_int(700000, 799999)]);
        $this->addToTeam($supervisor, $tech);

        return [$supervisor, $tech];
    }

    public function test_list_has_no_relations(): void
    {
        [$supervisor, $tech] = $this->teamWithTech();
        $this->appointment($tech);

        $item = $this->withToken($this->tokenFor($supervisor))->getJson('/api/supervisor/direct-appointments')
            ->assertOk()->assertJsonCount(1, 'data.items')->json('data.items.0');

        $this->assertArrayHasKey('book_id', $item);
        foreach (['payments', 'lines', 'technician', 'related_appointment'] as $key) {
            $this->assertArrayNotHasKey($key, $item);
        }
    }

    public function test_single_appointment_with_payments_and_lines_by_id_or_book_id(): void
    {
        [$supervisor, $tech] = $this->teamWithTech();
        $id = $this->appointment($tech);
        $bookId = DB::table('direct_appointments')->where('id', $id)->value('book_id');
        $token = $this->tokenFor($supervisor);

        foreach ([$id, $bookId] as $key) {
            $this->withToken($token)->getJson("/api/supervisor/direct-appointments/{$key}")
                ->assertOk()
                ->assertJsonPath('data.id', $id)
                ->assertJsonCount(1, 'data.payments')
                ->assertJsonCount(1, 'data.lines');
        }
    }

    public function test_single_appointment_of_another_team_is_404(): void
    {
        [$supervisor] = $this->teamWithTech();
        $outsider = $this->tech(['tech_id' => (string) random_int(800000, 899999)]);
        $id = $this->appointment($outsider);

        $this->withToken($this->tokenFor($supervisor))->getJson("/api/supervisor/direct-appointments/{$id}")->assertNotFound();
    }

    public function test_super_admin_creates_supervisor_with_team(): void
    {
        $t1 = $this->tech(['personnel_number' => 'PN-' . random_int(1000, 9999)]);
        $t2 = $this->tech();

        $response = $this->withToken($this->tokenFor($this->superAdmin()))->postJson('/api/support/supervisors/with-team', [
            'username' => 'team_lead', 'phone' => '0577' . random_int(100000, 999999),
            'technicians' => [$t1->personnel_number, $t2->phone],
        ])->assertCreated()->assertJsonCount(2, 'data.team');

        $supervisor = User::findOrFail($response->json('data.supervisor.id'));
        $this->assertTrue($supervisor->hasRole('supervisor'));
        $this->assertSame(2, SupervisorTechnician::where('supervisor_id', $supervisor->id)->count());
    }

    public function test_nothing_is_created_when_a_technician_is_not_found(): void
    {
        $t1 = $this->tech();

        $this->withToken($this->tokenFor($this->superAdmin()))->postJson('/api/support/supervisors/with-team', [
            'username' => 'half_team', 'phone' => '0588' . random_int(100000, 999999),
            'technicians' => [$t1->phone, 'NO-SUCH-TECH'],
        ])->assertStatus(422)->assertJsonPath('errors.not_found.0', 'NO-SUCH-TECH');

        $this->assertFalse(User::where('username', 'half_team')->exists());
        $this->assertFalse(SupervisorTechnician::where('technician_id', $t1->id)->exists());
    }

    public function test_technician_in_another_team_needs_move(): void
    {
        [$otherSupervisor, $tech] = $this->teamWithTech();
        $sa = $this->tokenFor($this->superAdmin());
        $phone = '0599' . random_int(100000, 999999);

        $this->withToken($sa)->postJson('/api/support/supervisors/with-team', [
            'username' => 'mover', 'phone' => $phone, 'technicians' => [$tech->phone],
        ])->assertStatus(422)->assertJsonPath('errors.in_other_team.0.current_supervisor_id', $otherSupervisor->id);

        $this->withToken($sa)->postJson('/api/support/supervisors/with-team', [
            'username' => 'mover', 'phone' => $phone, 'technicians' => [$tech->phone], 'move' => true,
        ])->assertCreated()->assertJsonCount(1, 'data.result.moved');
    }

    public function test_support_cannot_create_supervisor_with_team(): void
    {
        $tech = $this->tech();

        $this->withToken($this->tokenFor($this->support()))->postJson('/api/support/supervisors/with-team', [
            'username' => 'by_support', 'phone' => '0566' . random_int(100000, 999999), 'technicians' => [$tech->phone],
        ])->assertForbidden();

        $this->assertFalse(User::where('username', 'by_support')->exists());
    }
}
