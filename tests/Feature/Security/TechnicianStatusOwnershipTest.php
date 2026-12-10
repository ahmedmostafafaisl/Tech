<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\Api\NewDirectIntegrationController;
use App\Models\User;
use App\Repositories\Tech\TechRepository;
use App\Services\DY365\DyService;
use Mockery;

/**
 * Decision 1: the local status is the operational source of truth. Full, scheduled and single technician
 * syncs write DY365's value to dy_status only; a technician new to the app starts with DY365's status.
 */
class TechnicianStatusOwnershipTest extends SecurityTestCase
{
    private function dyTech(int $recId, string $status, array $extra = []): array
    {
        return array_merge([
            'TechnicianRecId' => $recId,
            'WarehouseId' => 'WH1',
            'PersonnelNumber' => "P{$recId}",
            'Username' => "dy_tech_{$recId}",
            'Email' => "dy{$recId}@example.test",
            'Phone' => '05' . str_pad((string) $recId, 8, '0', STR_PAD_LEFT),
            'PINCode' => '1234',
            'Image' => null,
            'Password' => 'pw',
            'Status' => $status,
            'TechnicianDepartment' => null,
            'MainWarehouses' => [],
        ], $extra);
    }

    public function test_full_sync_updates_dy_status_but_not_the_supervisors_status(): void
    {
        $tech = $this->tech(['technician_rec_id' => 900001, 'tech_id' => 900001, 'status' => 'inactive']);

        app(TechRepository::class)->syncTechnicians([$this->dyTech(900001, 'Active')]);

        $tech->refresh();
        $this->assertSame('inactive', $tech->status, 'a sync must never overwrite the local status');
        $this->assertSame('Active', $tech->dy_status);
    }

    public function test_full_sync_does_not_reactivate_or_deactivate_in_either_direction(): void
    {
        $tech = $this->tech(['technician_rec_id' => 900002, 'tech_id' => 900002, 'status' => 'active']);

        app(TechRepository::class)->syncTechnicians([$this->dyTech(900002, 'Inactive')]);

        $this->assertSame('active', $tech->fresh()->status);
        $this->assertSame('Inactive', $tech->fresh()->dy_status);
    }

    public function test_a_technician_new_to_the_app_starts_with_dy365_status(): void
    {
        app(TechRepository::class)->syncTechnicians([
            $this->dyTech(900003, 'Inactive'),
            $this->dyTech(900004, 'Active'),
        ]);

        $inactive = User::where('technician_rec_id', 900003)->firstOrFail();
        $active = User::where('technician_rec_id', 900004)->firstOrFail();

        $this->assertSame('inactive', $inactive->status);
        $this->assertSame('Inactive', $inactive->dy_status);
        $this->assertSame('active', $active->status);
    }

    public function test_single_technician_sync_keeps_the_local_status(): void
    {
        $tech = $this->tech(['technician_rec_id' => 900005, 'tech_id' => 900005, 'status' => 'inactive']);

        $dy = Mockery::mock(DyService::class);
        $dy->shouldReceive('getSingleTechnician')->andReturn(['Status' => true, 'Data' => $this->dyTech(900005, 'Active')]);
        $this->app->instance(DyService::class, $dy);

        app(NewDirectIntegrationController::class)->getSingleTechnician(900005);

        $tech->refresh();
        $this->assertSame('inactive', $tech->status);
        $this->assertSame('Active', $tech->dy_status);
    }

    public function test_supervisor_panel_shows_both_statuses(): void
    {
        $supervisor = $this->supervisor();
        $tech = $this->tech(['status' => 'inactive', 'dy_status' => 'Active']);
        $this->addToTeam($supervisor, $tech);

        $this->withToken($this->tokenFor($supervisor))
            ->getJson('/api/supervisor/technicians')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'inactive')
            ->assertJsonPath('data.0.dy_status', 'Active');
    }

    public function test_status_set_by_supervisor_survives_a_following_sync(): void
    {
        $supervisor = $this->supervisor();
        $tech = $this->tech(['technician_rec_id' => 900006, 'tech_id' => 900006, 'status' => 'active']);
        $this->addToTeam($supervisor, $tech);

        $this->withToken($this->tokenFor($supervisor))
            ->patchJson("/api/supervisor/technicians/{$tech->id}/status", ['status' => 'inactive', 'reason' => 'Test deactivation'])
            ->assertOk();

        app(TechRepository::class)->syncTechnicians([$this->dyTech(900006, 'Active')]);

        $this->assertSame('inactive', $tech->fresh()->status);
    }
}
