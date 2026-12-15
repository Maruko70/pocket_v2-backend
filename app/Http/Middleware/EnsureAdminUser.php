<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Laravel\Sanctum\PersonalAccessToken;

class EnsureAdminUser
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Get the bearer token from the request
        $token = $request->bearerToken();
        
        if (!$token) {
            return response()->json([
                'message' => 'Unauthenticated',
            ], 401);
        }

        // Find the token in the database
        $accessToken = PersonalAccessToken::findToken($token);
        
        // findToken() does not check expiry. Tokens issued before expiry existed
        // have no expires_at, so their age is checked as well.
        $expired = $accessToken && (
            $accessToken->expires_at?->isPast()
            || $accessToken->created_at?->lt(now()->subHours(config('dashboard.session_hours')))
        );

        if (!$accessToken || $expired) {
            return response()->json([
                'message' => 'Invalid token',
            ], 401);
        }

        // Get the tokenable model (should be AdminUser for dashboard)
        $user = $accessToken->tokenable;
        
        // Check if the token belongs to an AdminUser
        if (!$user || !($user instanceof \App\Models\AdminUser)) {
            return response()->json([
                'message' => 'Unauthorized. Admin access required.',
            ], 403);
        }

        // Set the authenticated user for the request
        auth()->setUser($user);
        
        // Also set it for Sanctum guard
        $request->setUserResolver(function () use ($user) {
            return $user;
        });

        return $next($request);
    }
}

