<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects any API request made with the token of an inactive account, and deletes that token.
 *
 * The User model already deletes all tokens when status becomes inactive; this is the second line for
 * changes that bypass model events (User::whereKey(..)->update([...]), a manual SQL fix). It runs on the
 * whole "api" group and only looks at requests that carry a bearer token, so public endpoints are untouched.
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();

        if ($bearer) {
            $token = PersonalAccessToken::findToken($bearer);
            $owner = $token?->tokenable;

            if ($owner !== null && ($owner->status ?? null) === 'inactive') {
                $token->delete();

                return response()->json([
                    'status'  => false,
                    'message' => 'Your account has been deactivated.',
                ], 401);
            }
        }

        return $next($request);
    }
}
