<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Traits\BusinessScoped;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class StaffController extends Controller
{
    use BusinessScoped;

    public function index(): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can manage staff.'], 403);
        }

        $staff = $this->scopeToCurrentBusiness(User::class)
            ->where('role', 'salesperson')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role,
                'status' => $u->status,
                'created_at' => optional($u->created_at)->format('Y-m-d'),
            ])->values();

        return response()->json(['staff' => $staff]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can create staff.'], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:' . User::class],
            'role' => ['required', 'string', 'in:admin,salesperson'],
            'password' => ['nullable', 'string', 'min:4'],
        ]);

        $plainPassword = ($validated['password'] ?? '') ?: '1234';

        $user = User::create($this->addBusinessId([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($plainPassword),
            'role' => $validated['role'],
            'status' => 'active',
        ]));

        event(new Registered($user));

        return response()->json([
            'message' => 'Staff created successfully.',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'status' => $user->status,
            ],
        ], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can update staff.'], 403);
        }

        $this->ensureBusinessOwnership($user);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:users,email,' . $user->id],
            'role' => ['required', 'string', 'in:admin,salesperson'],
            'status' => ['required', 'string', 'in:active,inactive'],
        ]);

        $user->update($validated);

        return response()->json([
            'message' => 'Staff updated successfully.',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'status' => $user->status,
            ],
        ]);
    }

    public function toggleStatus(User $user): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can toggle staff status.'], 403);
        }

        $this->ensureBusinessOwnership($user);

        $newStatus = $user->status === 'active' ? 'inactive' : 'active';
        $user->update(['status' => $newStatus]);

        return response()->json([
            'message' => "Staff status changed to {$newStatus}.",
            'status' => $newStatus,
        ]);
    }
}
