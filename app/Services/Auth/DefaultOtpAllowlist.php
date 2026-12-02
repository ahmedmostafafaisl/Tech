<?php

namespace App\Services\Auth;

use App\Models\Setting;

/**
 * Adds phone numbers to the default-OTP allowlist (`otp_default_phones`), without touching the switch or the code.
 *
 * This is additive and idempotent: existing numbers are kept, duplicates are silently absorbed, and nothing here can
 * turn the feature on or off. `*` is refused — the wildcard (every account) is only ever set from the server
 * (`php artisan otp:default set-phones "*"`), never over an authenticated HTTP request.
 */
final class DefaultOtpAllowlist
{
    public const MAX_PHONES_PER_CALL = 1000;

    /**
     * @param  array<int, string>  $phones  raw tokens, as given (not yet normalised or validated)
     * @return array{added: array<int,string>, already_present: array<int,string>, allowlist: array<int,string>}
     *
     * @throws \InvalidArgumentException  one of the given tokens is not a usable phone number, or is "*"
     */
    public function add(array $phones): array
    {
        // Format/`*` are already rejected by AddDefaultOtpPhonesRequest; this stays as defence in depth for any
        // other caller of the service.
        foreach ($phones as $token) {
            $token = trim((string) $token);

            if ($token === '*') {
                throw new \InvalidArgumentException('"*" (every account) cannot be set through this endpoint; use the otp:default artisan command.');
            }

            if (! DefaultOtp::isValidPhoneToken($token)) {
                throw new \InvalidArgumentException("\"{$token}\" is not a valid phone number (9-15 digits, optional +).");
            }
        }

        $existing = DefaultOtp::parsePhones((string) Setting::get(DefaultOtp::KEY_PHONES));
        $incoming = array_values(array_unique(array_map([DefaultOtp::class, 'normalizePhone'], $phones)));

        $added = array_values(array_diff($incoming, $existing));
        $already = array_values(array_intersect($incoming, $existing));
        $merged = array_values(array_unique(array_merge($existing, $incoming)));

        if ($added !== []) {
            Setting::updateOrCreate(['key' => DefaultOtp::KEY_PHONES], ['value' => implode(',', $merged)]);
        }

        return ['added' => $added, 'already_present' => $already, 'allowlist' => $merged];
    }

    /**
     * Removes phone numbers from the default-OTP allowlist, without touching the switch, the code, or the "*"
     * (apply-to-all) entry — use setApplyToAll() for that.
     *
     * @param  array<int, string>  $phones  raw tokens, as given (not yet normalised or validated)
     * @return array{removed: array<int,string>, not_found: array<int,string>, allowlist: array<int,string>}
     *
     * @throws \InvalidArgumentException  one of the given tokens is not a usable phone number, or is "*"
     */
    public function remove(array $phones): array
    {
        // Format/`*` are already rejected by RemoveDefaultOtpPhonesRequest; this stays as defence in depth.
        foreach ($phones as $token) {
            $token = trim((string) $token);

            if ($token === '*') {
                throw new \InvalidArgumentException('"*" (every account) is managed through the apply-to-all endpoint, not here.');
            }

            if (! DefaultOtp::isValidPhoneToken($token)) {
                throw new \InvalidArgumentException("\"{$token}\" is not a valid phone number (9-15 digits, optional +).");
            }
        }

        $existing = DefaultOtp::parsePhones((string) Setting::get(DefaultOtp::KEY_PHONES));
        $incoming = array_values(array_unique(array_map([DefaultOtp::class, 'normalizePhone'], $phones)));

        $removed = array_values(array_intersect($incoming, $existing));
        $notFound = array_values(array_diff($incoming, $existing));
        $remaining = array_values(array_diff($existing, $incoming));

        if ($removed !== []) {
            Setting::updateOrCreate(['key' => DefaultOtp::KEY_PHONES], ['value' => implode(',', $remaining)]);
        }

        return ['removed' => $removed, 'not_found' => $notFound, 'allowlist' => $remaining];
    }

    /**
     * Turns "apply to every account" on or off by adding/removing the literal "*" token in the allowlist. This is
     * the one place outside the artisan command allowed to set "*" — gated at the route level by the stricter
     * role:super_admin (not just super_admin|admin), same as the rest of this allowlist.
     *
     * This never bypasses DefaultOtp::resolve()'s own, separate safety net: "*" is honored only outside
     * production regardless of how it got into the setting, so turning this on in production has no effect
     * until the environment itself changes — it does not need to be re-disabled before a prod deploy.
     *
     * @return array{allowlist: array<int,string>, applies_to_all: bool}
     */
    public function setApplyToAll(bool $enabled): array
    {
        $existing = DefaultOtp::parsePhones((string) Setting::get(DefaultOtp::KEY_PHONES));

        $updated = $enabled
            ? array_values(array_unique(array_merge($existing, ['*'])))
            : array_values(array_diff($existing, ['*']));

        Setting::updateOrCreate(['key' => DefaultOtp::KEY_PHONES], ['value' => implode(',', $updated)]);

        return ['allowlist' => $updated, 'applies_to_all' => in_array('*', $updated, true)];
    }
}
