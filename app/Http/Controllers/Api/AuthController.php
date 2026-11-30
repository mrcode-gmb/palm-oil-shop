<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    /**
     * Authenticate a business admin or salesperson and issue a Sanctum token.
     */
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $email = Str::lower(trim($validated['email']));
        $throttleKey = Str::transliterate($email . '|' . $request->ip());

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return response()->json([
                'message' => trans('auth.throttle', [
                    'seconds' => $seconds,
                    'minutes' => ceil($seconds / 60),
                ]),
            ], 429);
        }

        $user = User::with('business')->where('email', $email)->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            RateLimiter::hit($throttleKey);

            return response()->json([
                'message' => 'Invalid email or password.',
                'errors' => [
                    'email' => [trans('auth.failed')],
                ],
            ], 422);
        }

        RateLimiter::clear($throttleKey);

        if ($user->isSuperAdmin()) {
            return response()->json([
                'message' => 'Super Admin accounts must sign in using the web portal.',
            ], 403);
        }

        if (! in_array($user->role, ['admin', 'salesperson'], true)) {
            return response()->json([
                'message' => 'Your role does not have access to the mobile app.',
            ], 403);
        }

        if (! $user->isActive()) {
            return response()->json([
                'message' => 'Your account is currently inactive. Please contact your Business Admin.',
            ], 403);
        }

        if (! $user->business_id || ! $user->business || ! $user->business->isActive()) {
            return response()->json([
                'message' => 'Your business account is inactive or unassigned. Please contact support.',
            ], 403);
        }

        $tokenName = trim((string) ($validated['device_name'] ?? '')) ?: 'smabgroup-mobile';
        $token = $user->createToken($tokenName)->plainTextToken;

        return response()->json([
            'message' => 'Login successful.',
            'token' => $token,
            'token_type' => 'Bearer',
            'user' => $this->formatUser($user),
            'business' => $this->formatBusiness($user->business),
        ]);
    }

    /**
     * Return the currently authenticated mobile user and their business.
     */
    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user()->loadMissing('business');

        return response()->json([
            'user' => $this->formatUser($user),
            'business' => $this->formatBusiness($user->business),
        ]);
    }

    /**
     * Revoke the active Sanctum token.
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json([
            'message' => 'Logged out successfully.',
        ]);
    }

    private function formatUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'status' => $user->status,
            'business_id' => $user->business_id,
        ];
    }

    private function formatBusiness(?Business $business): ?array
    {
        if (! $business) {
            return null;
        }

        return [
            'id' => $business->id,
            'name' => $business->name,
            'slug' => $business->slug,
            'business_type' => $business->business_type,
            'phone' => $business->phone,
            'email' => $business->email,
            'address' => $business->address,
            'status' => $business->status,
        ];
    }
}
