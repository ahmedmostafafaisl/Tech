<?php

namespace App\Services\Supervisor;

use App\Models\User;
use App\Services\Logs\UserLogService;

/**
 * Audit log for supervisor actions (user_logs, action "supervisor_*"). Strips any key that could carry a secret
 * (otp, password, token, pin), at any depth, so a caller cannot log one by mistake.
 */
class SupervisorAudit
{
    private const SECRET_KEY_PARTS = ['otp', 'password', 'token', 'pin', 'secret'];

    public function __construct(private readonly UserLogService $userLog) {}

    public function record(User $supervisor, string $action, string $en, string $ar, array $body = []): void
    {
        $this->userLog->create('supervisor_' . $action, $en, $ar, self::scrub($body), $supervisor->id);
    }

    public static function scrub(array $body): array
    {
        $clean = [];

        foreach ($body as $key => $value) {
            $lower = strtolower((string) $key);

            foreach (self::SECRET_KEY_PARTS as $part) {
                if (str_contains($lower, $part)) {
                    continue 2;
                }
            }

            $clean[$key] = is_array($value) ? self::scrub($value) : $value;
        }

        return $clean;
    }
}
