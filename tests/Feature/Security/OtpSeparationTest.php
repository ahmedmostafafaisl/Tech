<?php

namespace Tests\Feature\Security;

use App\Models\Setting;
use App\Services\Auth\DefaultOtp;
use App\Services\Supervisor\SupervisorTeam;
use Illuminate\Support\Facades\DB;

/**
 * Decision 4: technician and supervisor default OTPs are separate settings that never stand in for each other,
 * and a supervisor revealing technicians' OTPs is audited without the OTP values.
 */
class OtpSeparationTest extends SecurityTestCase
{
    private const TECH_CODE = '1111';
    private const SUPERVISOR_CODE = '2222';

    private function configure(array $techPhones, array $supervisorPhones): void
    {
        $norm = fn(array $phones) => implode(',', array_map([DefaultOtp::class, 'normalizePhone'], $phones));

        foreach ([
            DefaultOtp::KEY_ENABLED => 'true',
            DefaultOtp::KEY_CODE => self::TECH_CODE,
            DefaultOtp::KEY_PHONES => $norm($techPhones),
            SupervisorTeam::KEY_OTP_ENABLED => 'true',
            SupervisorTeam::KEY_OTP_CODE => self::SUPERVISOR_CODE,
            SupervisorTeam::KEY_OTP_PHONES => $norm($supervisorPhones),
        ] as $key => $value) {
            Setting::updateOrCreate(['key' => $key], ['value' => $value]);
        }
    }

    public function test_setting_keys_are_distinct_and_both_hidden_from_the_public_settings_api(): void
    {
        $tech = [DefaultOtp::KEY_ENABLED, DefaultOtp::KEY_CODE, DefaultOtp::KEY_PHONES];
        $supervisor = [SupervisorTeam::KEY_OTP_ENABLED, SupervisorTeam::KEY_OTP_CODE, SupervisorTeam::KEY_OTP_PHONES];

        $this->assertSame([], array_intersect($tech, $supervisor));

        foreach (array_merge($tech, $supervisor) as $key) {
            $this->assertTrue(DefaultOtp::isProtectedKey($key), "{$key} must be protected");
        }

        $this->configure(['0551110001'], ['0551110002']);
        $body = $this->getJson('/api/settings')->getContent();
        $this->assertStringNotContainsString(self::TECH_CODE, $body);
        $this->assertStringNotContainsString(self::SUPERVISOR_CODE, $body);
    }

    public function test_supervisor_cannot_log_in_with_the_technician_default_otp(): void
    {
        $supervisor = $this->supervisor();
        $this->configure([$supervisor->phone], [$supervisor->phone]);

        $this->postJson('/api/supervisor/auth/verify-otp', ['phone' => $supervisor->phone, 'otp' => self::TECH_CODE])
            ->assertUnauthorized();

        $this->postJson('/api/supervisor/auth/verify-otp', ['phone' => $supervisor->phone, 'otp' => self::SUPERVISOR_CODE])
            ->assertOk()->assertJsonStructure(['data' => ['token']]);
    }

    public function test_technician_default_otp_never_signs_in_a_supervisor_through_the_technician_login(): void
    {
        $supervisor = $this->supervisor();
        // Even when the supervisor's phone is (wrongly) on the technician allowlist.
        $this->configure([$supervisor->phone], []);

        $response = $this->postJson('/api/auth/verify-otp', ['phone' => $supervisor->phone, 'otp' => self::TECH_CODE]);

        $this->assertNotSame(200, $response->status(), 'supervisor must not get a token with the technician default OTP');
        $this->assertSame(0, $supervisor->tokens()->count());
    }

    public function test_technician_cannot_log_in_with_the_supervisor_default_otp(): void
    {
        $tech = $this->tech();
        $this->configure([], [$tech->phone]);

        $this->postJson('/api/supervisor/auth/verify-otp', ['phone' => $tech->phone, 'otp' => self::SUPERVISOR_CODE])
            ->assertUnauthorized();

        $response = $this->postJson('/api/auth/verify-otp', ['phone' => $tech->phone, 'otp' => self::SUPERVISOR_CODE]);
        $this->assertNotSame(200, $response->status());
        $this->assertSame(0, $tech->tokens()->count());
    }

    public function test_technician_default_otp_still_works_for_an_allowlisted_technician(): void
    {
        $tech = $this->tech();
        $this->configure([$tech->phone], []);

        $this->postJson('/api/auth/verify-otp', ['phone' => $tech->phone, 'otp' => self::TECH_CODE])->assertOk();
    }

    public function test_otp_reveal_is_audited_without_the_otp_value(): void
    {
        $supervisor = $this->supervisor();
        $tech = $this->tech();
        $this->addToTeam($supervisor, $tech);
        $tech->forceFill(['otp' => '4821', 'otp_expires_at' => now()->addMinutes(5)])->save();

        $this->withToken($this->tokenFor($supervisor))
            ->getJson('/api/supervisor/technicians')
            ->assertOk()
            ->assertJsonPath('data.0.latest_otp', '4821');

        $log = DB::table('user_logs')->where('action', 'supervisor_view_otp')->where('user_id', $supervisor->id)->first();

        $this->assertNotNull($log, 'the reveal must be audited');
        $this->assertStringContainsString((string) $tech->id, (string) $log->body);
        $this->assertStringNotContainsString('4821', json_encode((array) $log));
    }

    public function test_no_audit_entry_and_no_otp_when_nothing_is_pending(): void
    {
        $supervisor = $this->supervisor();
        $tech = $this->tech();
        $this->addToTeam($supervisor, $tech);
        $tech->forceFill(['otp' => '4821', 'otp_expires_at' => now()->subMinute()])->save();

        $this->withToken($this->tokenFor($supervisor))
            ->getJson('/api/supervisor/technicians')
            ->assertOk()
            ->assertJsonPath('data.0.latest_otp', null);

        $this->assertFalse(DB::table('user_logs')->where('action', 'supervisor_view_otp')->exists());
    }

    public function test_supervisor_only_sees_otps_of_their_own_team(): void
    {
        $supervisor = $this->supervisor();
        $outsider = $this->tech();
        $outsider->forceFill(['otp' => '7777', 'otp_expires_at' => now()->addMinutes(5)])->save();

        $body = $this->withToken($this->tokenFor($supervisor))->getJson('/api/supervisor/technicians')->assertOk()->getContent();

        $this->assertStringNotContainsString('7777', $body);
    }
}
