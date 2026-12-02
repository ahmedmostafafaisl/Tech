<?php

namespace App\Http\Controllers\Api\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\RemoveDefaultOtpPhonesRequest;
use App\Http\Requests\Settings\UpdateDefaultOtpApplyToAllRequest;
use App\Http\Requests\Settings\UpdateDefaultOtpCodeRequest;
use App\Http\Requests\Settings\UpdateDefaultOtpSwitchRequest;
use App\Models\Setting;
use App\Services\Auth\DefaultOtp;
use App\Services\Auth\DefaultOtpAllowlist;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Admin management of the optional default OTP (see App\Services\Auth\DefaultOtp), as an API-reachable
 * counterpart to `php artisan otp:default ...`. Every route here is behind auth:sanctum + role:super_admin
 * (routes/api.php) — stricter than the usual admin gate, because this controls a fixed OTP bypass.
 *
 * The 4-digit code itself is write-only through this controller: show() never returns it, only whether one
 * is set and valid — same as `php artisan otp:default status`, which also hides it.
 */
class DefaultOtpSettingsController extends Controller
{
    /** GET /settings/otp-default */
    public function show(): JsonResponse
    {
        $enabled        = Setting::isActive(DefaultOtp::KEY_ENABLED);
        $code           = trim((string) Setting::get(DefaultOtp::KEY_CODE));
        $phones         = DefaultOtp::parsePhones((string) Setting::get(DefaultOtp::KEY_PHONES));
        $production     = app()->environment('production');
        $appliesToAll   = in_array('*', $phones, true);
        $specificPhones = array_values(array_diff($phones, ['*']));
        $appliesToAllEffective = $appliesToAll && ! $production;

        $active = $enabled
            && DefaultOtp::isValidCode($code)
            && ($specificPhones !== [] || $appliesToAllEffective);

        return response()->json([
            'status' => true,
            'data' => [
                'environment' => app()->environment(),
                'enabled' => $enabled,
                'code_set' => $code !== '',
                'code_valid' => $code !== '' && DefaultOtp::isValidCode($code),
                'applies_to_all' => $appliesToAll,
                'applies_to_all_effective' => $appliesToAllEffective,
                'phones' => $specificPhones,
                'phones_count' => count($specificPhones),
                // Whether the default OTP is actually live for anyone right now, all conditions considered.
                'active' => $active,
                'note' => ($production && $appliesToAll)
                    ? '"applies_to_all" is set but ignored in production — only the specific phones above count there.'
                    : null,
            ],
        ]);
    }

    /** PUT /settings/otp-default/switch  { "enabled": true|false } */
    public function updateSwitch(UpdateDefaultOtpSwitchRequest $request): JsonResponse
    {
        $enabled = (bool) $request->validated()['enabled'];

        if ($enabled) {
            $code   = trim((string) Setting::get(DefaultOtp::KEY_CODE));
            $phones = DefaultOtp::parsePhones((string) Setting::get(DefaultOtp::KEY_PHONES));

            if (! DefaultOtp::isValidCode($code)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Set a 4-digit code first (PUT /settings/otp-default/code).',
                ], 422);
            }

            if ($phones === []) {
                return response()->json([
                    'status' => false,
                    'message' => 'Add at least one phone number, or turn on apply-to-all, first.',
                ], 422);
            }
        }

        Setting::updateOrCreate(['key' => DefaultOtp::KEY_ENABLED], ['value' => $enabled ? 'true' : 'false']);

        $this->audit($enabled ? 'enable' : 'disable');

        return response()->json([
            'status' => true,
            'message' => 'Default OTP is now ' . ($enabled ? 'ON' : 'OFF') . '.',
        ]);
    }

    /** PUT /settings/otp-default/code  { "code": "1234" } */
    public function updateCode(UpdateDefaultOtpCodeRequest $request): JsonResponse
    {
        Setting::updateOrCreate(
            ['key' => DefaultOtp::KEY_CODE],
            ['value' => $request->validated()['code']]
        );

        $this->audit('set-code');

        // Never echoed back, logged, or returned — same as the artisan command.
        return response()->json(['status' => true, 'message' => 'Code saved.']);
    }

    /** DELETE /settings/otp-default/phones  { "phones": ["0501234567", ...] } */
    public function removePhones(RemoveDefaultOtpPhonesRequest $request, DefaultOtpAllowlist $allowlist): JsonResponse
    {
        try {
            $result = $allowlist->remove($request->validated()['phones']);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }

        if ($result['removed'] !== []) {
            Log::warning('Default OTP allowlist: numbers removed', [
                'removed' => $result['removed'],
                'by_user_id' => Auth::id(),
                'by_email' => Auth::user()?->email,
                'environment' => app()->environment(),
            ]);
        }

        return response()->json([
            'status' => true,
            'message' => $result['removed'] === []
                ? 'No numbers removed: none of the given numbers were on the allowlist.'
                : count($result['removed']) . ' number(s) removed from the default OTP allowlist.',
            'data' => $result,
        ]);
    }

    /** PUT /settings/otp-default/apply-to-all  { "enabled": true|false } */
    public function updateApplyToAll(UpdateDefaultOtpApplyToAllRequest $request, DefaultOtpAllowlist $allowlist): JsonResponse
    {
        $enabled = (bool) $request->validated()['enabled'];
        $result = $allowlist->setApplyToAll($enabled);

        $this->audit($enabled ? 'apply-to-all-on' : 'apply-to-all-off');

        $message = 'Apply-to-all is now ' . ($enabled ? 'ON' : 'OFF') . '.';
        if ($enabled && app()->environment('production')) {
            $message .= ' Ignored in production — only specific phone numbers count there.';
        }

        return response()->json(['status' => true, 'message' => $message, 'data' => $result]);
    }

    /** Who changed what is logged; the code itself never is — same convention as the artisan command. */
    private function audit(string $action): void
    {
        Log::warning('Default OTP setting changed', [
            'action' => $action,
            'by_user_id' => Auth::id(),
            'by_email' => Auth::user()?->email,
            'env' => app()->environment(),
        ]);
    }
}
