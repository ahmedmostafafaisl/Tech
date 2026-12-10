<?php

namespace Tests\Feature\Security;

use App\Models\User;

/**
 * Decision 3: deactivating a technician or supervisor invalidates the tokens they already hold, not only
 * future logins.
 */
class TokenRevocationTest extends SecurityTestCase
{
    public function test_supervisor_deactivating_a_technician_kills_the_technicians_token(): void
    {
        $supervisor = $this->supervisor();
        $tech = $this->tech();
        $this->addToTeam($supervisor, $tech);
        $techToken = $this->tokenFor($tech);

        $this->withToken($techToken)->getJson('/api/user')->assertOk();

        $this->withToken($this->tokenFor($supervisor))
            ->patchJson("/api/supervisor/technicians/{$tech->id}/status", ['status' => 'inactive', 'reason' => 'Test deactivation'])
            ->assertOk();

        $this->withToken($techToken)->getJson('/api/user')->assertUnauthorized();
        $this->assertSame(0, $tech->tokens()->count());
    }

    public function test_deactivating_a_technician_through_users_status_api_kills_the_token(): void
    {
        $tech = $this->tech();
        $techToken = $this->tokenFor($tech);

        $this->withToken($this->tokenFor($this->superAdmin()))
            ->postJson("/api/users/{$tech->id}/status", ['status' => 'inactive'])
            ->assertOk();

        $this->withToken($techToken)->getJson('/api/user')->assertUnauthorized();
    }

    public function test_deactivating_a_supervisor_from_support_kills_the_supervisors_token(): void
    {
        $supervisor = $this->supervisor();
        $supervisorToken = $this->tokenFor($supervisor);

        $this->withToken($supervisorToken)->getJson('/api/supervisor/me')->assertOk();

        $this->withToken($this->tokenFor($this->support()))
            ->putJson("/api/support/supervisors/{$supervisor->id}", ['status' => 'inactive'])
            ->assertOk();

        $this->withToken($supervisorToken)->getJson('/api/supervisor/me')->assertUnauthorized();
        $this->withToken($supervisorToken)->getJson('/api/supervisor/technicians')->assertUnauthorized();
    }

    public function test_deactivating_a_supervisor_through_users_status_api_kills_the_token(): void
    {
        $supervisor = $this->supervisor();
        $supervisorToken = $this->tokenFor($supervisor);

        $this->withToken($this->tokenFor($this->superAdmin()))
            ->postJson("/api/users/{$supervisor->id}/status", ['status' => 'inactive'])
            ->assertOk();

        $this->withToken($supervisorToken)->getJson('/api/supervisor/me')->assertUnauthorized();
    }

    public function test_a_deactivation_that_bypasses_model_events_is_still_enforced_per_request(): void
    {
        $tech = $this->tech();
        $techToken = $this->tokenFor($tech);

        // Query-builder update: no model events, so the tokens survive in the table...
        User::whereKey($tech->id)->update(['status' => 'inactive']);
        $this->assertSame(1, $tech->tokens()->count());

        // ...but the middleware refuses the request and deletes the token it was made with.
        $this->withToken($techToken)->getJson('/api/user')->assertUnauthorized();
        $this->assertSame(0, $tech->tokens()->count());
    }

    public function test_reactivating_does_not_bring_old_tokens_back(): void
    {
        $tech = $this->tech();
        $techToken = $this->tokenFor($tech);

        $tech->update(['status' => 'inactive']);
        $tech->update(['status' => 'active']);

        $this->withToken($techToken)->getJson('/api/user')->assertUnauthorized();
    }

    public function test_active_users_tokens_keep_working(): void
    {
        $tech = $this->tech();
        $token = $this->tokenFor($tech);

        $tech->update(['username' => 'still_active']);

        $this->withToken($token)->getJson('/api/user')->assertOk();
    }
}
