<?php

namespace App\Services\Supervisor;

use App\Models\Setting;
use App\Models\SupervisorTechnician;
use App\Models\User;
use App\Services\Auth\DefaultOtp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Supervisor teams and the supervisor default OTP — shared by the Support panel (which assigns teams) and the
 * supervisor panel (which only ever sees its own team).
 */
final class SupervisorTeam
{
    public const KEY_OTP_ENABLED = 'otp_default_supervisor_enabled';
    public const KEY_OTP_CODE = 'otp_default_supervisor_code';
    public const KEY_OTP_PHONES = 'otp_default_supervisor_phones';

    /** Technicians (users of type tech) in this supervisor's team. */
    public static function technicians(User $supervisor): Builder
    {
        return User::query()
            ->where('type', 'tech')
            ->whereIn('id', SupervisorTechnician::where('supervisor_id', $supervisor->id)->select('technician_id'));
    }

    /** The technician (users.id) if — and only if — they are in this supervisor's team. */
    public static function technician(User $supervisor, int $technicianUserId): ?User
    {
        return self::technicians($supervisor)->whereKey($technicianUserId)->first();
    }

    /** DY365 worker ids (tech_id) of the team. */
    public static function techIds(User $supervisor): Collection
    {
        return self::technicians($supervisor)->whereNotNull('tech_id')->pluck('tech_id')->map(fn($v) => (string) $v);
    }

    /**
     * Finds a technician by any one identifier: phone (any usual Saudi format), personnel number, or DY365
     * RecId (tech_id / technician_rec_id). Returns all matches, so an ambiguous identifier can be reported.
     */
    public static function findTechnicians(string $identifier): Collection
    {
        $identifier = trim($identifier);
        $phones = self::phoneVariants($identifier);

        return User::query()
            ->where('type', 'tech')
            ->where(function (Builder $q) use ($identifier, $phones) {
                $q->where('personnel_number', $identifier)
                    ->orWhere('tech_id', $identifier)
                    ->orWhere('technician_rec_id', $identifier);

                if ($phones !== []) {
                    $q->orWhereIn('phone', $phones);
                }
            })
            ->get();
    }

    /** The ways a Saudi mobile is stored across the app: 05XXXXXXXX, 5XXXXXXXX, 9665XXXXXXXX, +9665XXXXXXXX. */
    public static function phoneVariants(string $phone): array
    {
        $digits = preg_replace('/\D+/', '', $phone);

        if (strlen($digits) < 9) {
            return [];
        }

        $local = DefaultOtp::normalizePhone($digits);                 // 05XXXXXXXX
        $nine = ltrim($local, '0');                                   // 5XXXXXXXX

        return array_values(array_unique([$phone, $digits, $local, $nine, "966{$nine}", "+966{$nine}"]));
    }

    /** The supervisor default OTP for this phone right now, or null (switch off, no valid code, not allowed). */
    public static function defaultOtpFor(?string $phone): ?string
    {
        return DefaultOtp::resolve(
            Setting::isActive(self::KEY_OTP_ENABLED),
            Setting::get(self::KEY_OTP_CODE),
            Setting::get(self::KEY_OTP_PHONES),
            $phone,
            app()->environment('production')
        );
    }
}
