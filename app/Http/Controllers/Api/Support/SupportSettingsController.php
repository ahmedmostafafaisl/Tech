<?php

namespace App\Http\Controllers\Api\Support;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\Logs\UserLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Support panel — the settings Support changes most often. The default-OTP settings have their own
 * endpoints (DefaultOtpSettingsController, also under /support/settings/otp-default).
 */
class SupportSettingsController extends Controller
{
    public function __construct(private readonly UserLogService $userLog) {}

    /** GET /support/settings */
    public function index(): JsonResponse
    {
        return response()->json([
            'status' => true,
            'data' => [
                'appointment_cooldown_minutes' => (int) Setting::get('appointment_cooldown_minutes', 15),
                'update_version' => (string) Setting::get('update_version', '1.4.0'),
            ],
        ]);
    }

    /** PUT /support/settings/appointment-cooldown { value } — minutes; 0 turns the cooldown off. */
    public function updateCooldown(Request $request): JsonResponse
    {
        $validated = $request->validate(['value' => 'required|integer|min:0|max:1440']);

        return $this->save('appointment_cooldown_minutes', (string) $validated['value']);
    }

    /** PUT /support/settings/update-version { value } — app version required by auth/verify-pin. */
    public function updateVersion(Request $request): JsonResponse
    {
        $validated = $request->validate(['value' => ['required', 'string', 'max:20', 'regex:/^\d+(\.\d+){0,3}$/']]);

        return $this->save('update_version', $validated['value']);
    }

    private function save(string $key, string $value): JsonResponse
    {
        $before = Setting::get($key);

        // updateOrCreate, so a missing row is created instead of the change being silently dropped.
        Setting::updateOrCreate(['key' => $key], ['value' => $value]);

        try {
            $this->userLog->create(
                action: 'support_update_setting',
                descriptionEn: "Support changed setting {$key}",
                descriptionAr: "تعديل الإعداد {$key} من الدعم",
                body: ['key' => $key, 'before' => $before, 'after' => $value],
                userId: Auth::id()
            );
        } catch (\Throwable) {
            // logging must never block the action
        }

        return response()->json(['status' => true, 'message' => 'Setting saved.', 'data' => [$key => $value]]);
    }
}
