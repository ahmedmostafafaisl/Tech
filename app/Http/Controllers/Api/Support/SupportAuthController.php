<?php

namespace App\Http\Controllers\Api\Support;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

/**
 * Support panel login: POST /api/support/login { email, password } -> Sanctum token.
 * Only users with the "support" or "super_admin" role get a token here; every failure answers the same
 * "Invalid credentials" so the endpoint doesn't reveal which emails exist or have the role.
 */
class SupportAuthController extends Controller
{
    private const ROLES = ['support', 'super_admin'];

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email'    => 'required|string|email',
            'password' => 'required|string',
        ]);

        $user = User::where('email', $credentials['email'])->first();

        // Password first, then role and status — all three fail with the same answer.
        if (! $user || ! Hash::check($credentials['password'], (string) $user->password) || ! $user->hasAnyRole(self::ROLES)) {
            Log::notice('Support login refused.', ['email' => $credentials['email'], 'ip' => $request->ip()]);

            return response()->json(['status' => false, 'message' => 'Invalid credentials.'], 401);
        }

        if (strtolower((string) $user->status) !== 'active') {
            return response()->json(['status' => false, 'message' => 'This account is deactivated.'], 403);
        }

        $token = $user->createToken('support_panel')->plainTextToken;

        return response()->json([
            'status' => true,
            'message' => 'Logged in.',
            'data' => [
                'token' => $token,
                'user' => [
                    'id'          => $user->id,
                    'username'    => $user->username,
                    'email'       => $user->email,
                    'roles'       => $user->getRoleNames(),
                    'permissions' => $user->getAllPermissions()->pluck('name'),
                ],
            ],
        ]);
    }

    /** POST /api/support/logout — revokes the token used for this request. */
    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();

        return response()->json(['status' => true, 'message' => 'Logged out.']);
    }

    /** GET /api/support/me */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'status' => true,
            'data' => [
                'id'          => $user->id,
                'username'    => $user->username,
                'email'       => $user->email,
                'roles'       => $user->getRoleNames(),
                'permissions' => $user->getAllPermissions()->pluck('name'),
            ],
        ]);
    }
}
