<?php

namespace Tests\Feature\Supervisor;

use App\Models\Setting;
use App\Services\Payment\TechnicianSendCooldown;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

/**
 * Cooldown is excluded from the supervisor panel: no endpoint, no action that clears / resets / bypasses it,
 * and the existing mechanism behaves exactly as before.
 */
class CooldownExclusionTest extends SupervisorPanelTestCase
{
    public function test_no_supervisor_route_mentions_cooldown(): void
    {
        $supervisorRoutes = collect(Route::getRoutes()->getRoutes())->filter(fn($r) => str_starts_with($r->uri(), 'api/supervisor'));

        $this->assertNotEmpty($supervisorRoutes);

        foreach ($supervisorRoutes as $route) {
            $haystack = strtolower($route->uri() . ' ' . $route->getActionName() . ' ' . ($route->getName() ?? ''));
            $this->assertStringNotContainsString('cooldown', $haystack, "Supervisor route exposes cooldown: {$route->uri()}");
        }
    }

    public function test_supervisor_code_never_touches_the_cooldown_override(): void
    {
        $files = array_merge(
            glob(app_path('Services/Supervisor/*.php')),
            glob(app_path('Http/Controllers/Api/Supervisor/*.php')),
            glob(app_path('Http/Requests/Supervisor/*.php')),
        );

        foreach ($files as $file) {
            $code = file_get_contents($file);
            $this->assertStringNotContainsString('allowOnce', $code, $file);
            $this->assertStringNotContainsString('clearCooldown', $code, $file);
            $this->assertStringNotContainsString('TechnicianSendCooldown', $code, $file);
            $this->assertStringNotContainsString('appointment_cooldown_minutes', $code, $file);
        }
    }

    public function test_supervisor_actions_leave_cooldown_state_unchanged(): void
    {
        [$supervisor, $member] = $this->team();
        Setting::updateOrCreate(['key' => 'appointment_cooldown_minutes'], ['value' => '15']);
        $this->appointment($member, ['complete_v2_calling' => 'done:' . now()->subMinutes(5)->format('Y-m-d H:i:s')]);
        $failed = $this->appointment($member, ['complete_v2_calling' => 'failed:2026-12-10 09:00:00']);
        $cooldown = app(TechnicianSendCooldown::class);

        $before = $cooldown->remainingSeconds($member->tech_id, $failed->book_id);
        $this->assertGreaterThan(0, $before);

        // Try every supervisor action on that appointment (DY365 unreachable here; outcome irrelevant).
        $token = $this->tokenFor($supervisor);
        $this->withToken($token)->postJson("/api/supervisor/direct-appointments/{$failed->id}/retry-completion");
        $this->withToken($token)->getJson("/api/supervisor/direct-appointments/{$failed->id}/diagnostics");
        $this->withToken($token)->postJson("/api/supervisor/direct-appointments/{$failed->id}/resend-attachments");
        $this->withToken($token)->postJson("/api/supervisor/direct-appointments/{$failed->id}/resend-invoice");

        $this->assertFalse(TechnicianSendCooldown::hasOverride($failed->book_id), 'a supervisor action created a cooldown override');
        $this->assertFalse(Cache::has("support_cooldown_override:{$failed->book_id}"));
        $after = $cooldown->remainingSeconds($member->tech_id, $failed->book_id);
        $this->assertGreaterThan(0, $after);
        $this->assertLessThanOrEqual($before, $after);
        $this->assertSame('15', Setting::get('appointment_cooldown_minutes'));
    }

    public function test_existing_cooldown_behaviour_is_unchanged(): void
    {
        [, $member] = $this->team();
        Setting::updateOrCreate(['key' => 'appointment_cooldown_minutes'], ['value' => '15']);
        $cooldown = app(TechnicianSendCooldown::class);

        $this->assertNull($cooldown->remainingSeconds($member->tech_id), 'free before any send');

        $sent = $this->appointment($member, ['complete_v2_calling' => 'done:' . now()->subMinutes(5)->format('Y-m-d H:i:s')]);
        $remaining = $cooldown->remainingSeconds($member->tech_id);
        $this->assertEqualsWithDelta(600, $remaining, 5, '15-minute cooldown, 5 minutes elapsed');

        // The appointment itself never counts against itself.
        $this->assertNull($cooldown->remainingSeconds($member->tech_id, $sent->book_id));

        // Support's one-appointment override still works as before.
        $other = $this->appointment($member);
        TechnicianSendCooldown::allowOnce($other->book_id);
        $this->assertNull($cooldown->remainingSeconds($member->tech_id, $other->book_id));

        // Setting 0 disables it.
        Setting::updateOrCreate(['key' => 'appointment_cooldown_minutes'], ['value' => '0']);
        $this->assertNull($cooldown->remainingSeconds($member->tech_id));
    }

    public function test_support_cooldown_endpoints_still_exist_and_stay_support_only(): void
    {
        $names = collect(Route::getRoutes()->getRoutes())->map(fn($r) => $r->uri())->all();

        $this->assertContains('api/support/direct-appointments/{id}/clear-cooldown', $names);
        $this->assertContains('api/support/settings/appointment-cooldown', $names);

        [$supervisor, $member] = $this->team();
        $appointment = $this->appointment($member);

        $this->withToken($this->tokenFor($supervisor))
            ->postJson("/api/support/direct-appointments/{$appointment->id}/clear-cooldown")
            ->assertForbidden();
        $this->withToken($this->tokenFor($supervisor))
            ->putJson('/api/support/settings/appointment-cooldown', ['minutes' => 0])
            ->assertForbidden();
    }
}
