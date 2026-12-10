<?php

namespace App\Http\Controllers\Api\Supervisor;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Repositories\Interfaces\UserRepositoryInterface;
use App\Services\Auth\AuthAttemptLimiter;
use App\Services\Supervisor\SupervisorTeam;
use App\Services\TaqnyatSmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Supervisor login by mobile number + OTP (no PIN): POST /api/supervisor/auth/send-otp, then
 * POST /api/supervisor/auth/verify-otp -> Sanctum token.
 *
 * The OTP is issued and stored exactly like a technician's (UserRepository::issueOtp: random 4 digits, short
 * expiry, single use, sent by SMS). A supervisor whose phone is on the SUPERVISOR default-OTP allowlist may
 * also use the supervisor default code (SupervisorTeam::defaultOtpFor) — separate from the technicians'
 * default OTP. send-otp answers the same for every phone, so it doesn't reveal who is a supervisor.
 */
class SupervisorAuthController extends Controller
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly TaqnyatSmsService $sms,
    ) {}

    public function sendOtp(Request $request): JsonResponse
    {
        $request->validate(['phone' => 'required|string|max:20']);

        $supervisor = $this->findSupervisor($request->phone);

        if ($supervisor) {
            $otp = $this->users->issueOtp($supervisor);

            try {
                $this->sms->sendOtp($supervisor->phone, $otp);
            } catch (\Throwable $e) {
                Log::error('Supervisor OTP SMS failed.', ['user_id' => $supervisor->id, 'error' => $e->getMessage()]);
            }
        } else {
            Log::notice('Supervisor OTP requested for a phone that is not an active supervisor.', ['phone' => $request->phone, 'ip' => $request->ip()]);
        }

        return response()->json(['status' => true, 'message' => 'If this number belongs to a supervisor, an OTP has been sent.']);
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $request->validate([
            'phone' => 'required|string|max:20',
            'otp'   => 'required|string|max:10',
        ]);

        $supervisor = $this->findSupervisor($request->phone);

        if (! $supervisor) {
            return response()->json(['status' => false, 'message' => 'Invalid OTP.'], 401);
        }

        $limiter = AuthAttemptLimiter::otp($supervisor->id);

        if ($limiter->tooManyAttempts()) {
            return response()->json(['status' => false, 'message' => 'Too many attempts. Please try again later.'], 429);
        }

        $given = trim((string) $request->otp);
        $stored = (string) ($supervisor->otp ?? '');
        $issuedMatches = $given !== '' && $stored !== ''
            && $supervisor->otp_expires_at !== null && $supervisor->otp_expires_at->isFuture()
            && hash_equals($stored, $given);

        $default = SupervisorTeam::defaultOtpFor($supervisor->phone);
        $defaultMatches = $default !== null && $given !== '' && hash_equals($default, $given);

        if (! $issuedMatches && ! $defaultMatches) {
            $limiter->hit();

            return response()->json(['status' => false, 'message' => 'Invalid OTP.'], 401);
        }

        // Single use: burn the issued code.
        $supervisor->forceFill(['otp' => null, 'otp_expires_at' => null, 'otp_verified_until' => null])->save();
        $limiter->clear();

        Log::info('Supervisor logged in.', ['user_id' => $supervisor->id, 'via_default_otp' => ! $issuedMatches]);

        return response()->json([
            'status' => true,
            'message' => 'Logged in.',
            'data' => [
                'token' => $supervisor->createToken('supervisor_panel')->plainTextToken,
                'user' => $this->profile($supervisor),
            ],
        ]);
    }

    /** GET /api/supervisor/me */
    public function me(Request $request): JsonResponse
    {
        $supervisor = $request->user();

        return response()->json([
            'status' => true,
            'data' => $this->profile($supervisor) + [
                'team_size' => SupervisorTeam::technicians($supervisor)->count(),
            ],
        ]);
    }

    /** POST /api/supervisor/logout */
    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();

        return response()->json(['status' => true, 'message' => 'Logged out.']);
    }

    private function findSupervisor(string $phone): ?User
    {
        $variants = SupervisorTeam::phoneVariants($phone);

        if ($variants === []) {
            return null;
        }

        return User::whereIn('phone', $variants)
            ->where('status', 'active')
            ->get()
            ->first(fn(User $u) => $u->hasRole('supervisor'));
    }

    private function profile(User $user): array
    {
        return [
            'id' => $user->id,
            'username' => $user->username,
            'phone' => $user->phone,
            'email' => $user->email,
            'roles' => $user->getRoleNames(),
        ];
    }
}
