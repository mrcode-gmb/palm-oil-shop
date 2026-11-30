<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Module7ApiTest extends TestCase
{
    use DatabaseTransactions;

    public function test_admin_can_manage_staff_view_reports_and_update_profile(): void
    {
        $business = Business::create([
            'name' => 'Mod7 Shop ' . Str::random(5),
            'slug' => 'mod7-shop-' . Str::lower(Str::random(8)),
            'status' => 'active',
        ]);

        $admin = User::factory()->create([
            'email' => 'mod7-admin-' . Str::lower(Str::random(6)) . '@example.com',
            'password' => Hash::make('OldPass123'),
            'role' => 'admin',
            'status' => 'active',
            'business_id' => $business->id,
        ]);

        Sanctum::actingAs($admin);

        // Staff create & toggle
        $staffEmail = 'new-staff-' . Str::lower(Str::random(6)) . '@example.com';
        $createRes = $this->postJson('/api/v1/staff', [
            'name' => 'Staff One',
            'email' => $staffEmail,
            'role' => 'salesperson',
        ])->assertCreated();

        $staffId = $createRes->json('user.id');

        $this->patchJson("/api/v1/staff/{$staffId}/toggle-status")
            ->assertOk()
            ->assertJsonPath('status', 'inactive');

        $this->getJson('/api/v1/staff')
            ->assertOk()
            ->assertJsonCount(1, 'staff');

        // Reports
        $this->getJson('/api/v1/reports/overview')->assertOk();
        $this->getJson('/api/v1/reports/sales')->assertOk();
        $this->getJson('/api/v1/reports/profit')->assertOk();
        $this->getJson('/api/v1/reports/inventory')->assertOk();

        // Profile update & password change
        $this->putJson('/api/v1/profile', [
            'name' => 'Updated Admin Name',
            'email' => $admin->email,
        ])->assertOk()->assertJsonPath('user.name', 'Updated Admin Name');

        $this->putJson('/api/v1/profile/password', [
            'current_password' => 'OldPass123',
            'password' => 'NewPass123',
            'password_confirmation' => 'NewPass123',
        ])->assertOk();
    }
}
