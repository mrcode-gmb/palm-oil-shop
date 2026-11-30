<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use DatabaseTransactions;

    public function test_business_admin_and_salesperson_can_login_and_fetch_profile(): void
    {
        $business = Business::create([
            'name' => 'Mobile Test Shop ' . Str::random(5),
            'slug' => 'mobile-test-shop-' . Str::lower(Str::random(8)),
            'business_type' => 'Retail',
            'status' => 'active',
        ]);

        $admin = User::factory()->create([
            'email' => 'mobile-admin-' . Str::lower(Str::random(6)) . '@example.com',
            'password' => Hash::make('Secret@123'),
            'role' => 'admin',
            'status' => 'active',
            'business_id' => $business->id,
        ]);

        $loginResponse = $this->postJson('/api/v1/auth/login', [
            'email' => $admin->email,
            'password' => 'Secret@123',
            'device_name' => 'pixel-test',
        ]);

        $loginResponse->assertOk()
            ->assertJsonStructure([
                'message',
                'token',
                'token_type',
                'user' => ['id', 'name', 'email', 'role', 'status', 'business_id'],
                'business' => ['id', 'name', 'slug', 'business_type', 'status'],
            ])
            ->assertJsonPath('user.role', 'admin')
            ->assertJsonPath('business.id', $business->id);

        $token = $loginResponse->json('token');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', $admin->email);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/auth/logout')
            ->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_type' => User::class,
            'tokenable_id' => $admin->id,
        ]);
    }

    public function test_super_admin_is_blocked_from_mobile_login(): void
    {
        $superAdmin = User::factory()->create([
            'email' => 'mobile-super-' . Str::lower(Str::random(6)) . '@example.com',
            'password' => Hash::make('Secret@123'),
            'role' => 'super_admin',
            'status' => 'active',
            'business_id' => null,
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => $superAdmin->email,
            'password' => 'Secret@123',
        ])->assertForbidden();
    }

    public function test_inactive_user_and_inactive_business_cannot_login(): void
    {
        $activeBusiness = Business::create([
            'name' => 'Active Shop ' . Str::random(5),
            'slug' => 'active-shop-' . Str::lower(Str::random(8)),
            'status' => 'active',
        ]);

        $inactiveUser = User::factory()->create([
            'email' => 'inactive-staff-' . Str::lower(Str::random(6)) . '@example.com',
            'password' => Hash::make('Secret@123'),
            'role' => 'salesperson',
            'status' => 'inactive',
            'business_id' => $activeBusiness->id,
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => $inactiveUser->email,
            'password' => 'Secret@123',
        ])->assertForbidden();

        $inactiveBusiness = Business::create([
            'name' => 'Paused Shop ' . Str::random(5),
            'slug' => 'paused-shop-' . Str::lower(Str::random(8)),
            'status' => 'inactive',
        ]);

        $staff = User::factory()->create([
            'email' => 'paused-staff-' . Str::lower(Str::random(6)) . '@example.com',
            'password' => Hash::make('Secret@123'),
            'role' => 'salesperson',
            'status' => 'active',
            'business_id' => $inactiveBusiness->id,
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => $staff->email,
            'password' => 'Secret@123',
        ])->assertForbidden();
    }

    public function test_invalid_credentials_return_validation_error(): void
    {
        $business = Business::create([
            'name' => 'Cred Test Shop ' . Str::random(5),
            'slug' => 'cred-test-' . Str::lower(Str::random(8)),
            'status' => 'active',
        ]);

        $user = User::factory()->create([
            'email' => 'cred-staff-' . Str::lower(Str::random(6)) . '@example.com',
            'password' => Hash::make('Secret@123'),
            'role' => 'salesperson',
            'status' => 'active',
            'business_id' => $business->id,
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'WrongPassword',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }
}
