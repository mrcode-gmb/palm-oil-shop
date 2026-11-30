<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMobileBusinessAccess
{
    /**
     * Allow only active business admins and salespeople from active businesses.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if ($user->isSuperAdmin() || ! in_array($user->role, ['admin', 'salesperson'], true)) {
            return response()->json([
                'message' => 'Mobile app access is restricted to business admins and salespeople.',
            ], 403);
        }

        if (! $user->isActive()) {
            return response()->json([
                'message' => 'Your user account is inactive. Please contact your administrator.',
            ], 403);
        }

        $user->loadMissing('business');

        if (! $user->business_id || ! $user->business || ! $user->business->isActive()) {
            return response()->json([
                'message' => 'Your business account is inactive or unassigned. Please contact support.',
            ], 403);
        }

        return $next($request);
    }
}
