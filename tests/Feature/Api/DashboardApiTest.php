<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DashboardApiTest extends TestCase
{
    use DatabaseTransactions;

    public function test_admin_and_salesperson_receive_role_specific_dashboards(): void
    {
        $business = Business::create([
            'name' => 'Dashboard Shop ' . Str::random(5),
            'slug' => 'dash-shop-' . Str::lower(Str::random(8)),
            'status' => 'active',
        ]);

        $admin = User::factory()->create([
            'email' => 'dash-admin-' . Str::lower(Str::random(6)) . '@example.com',
            'password' => Hash::make('Secret@123'),
            'role' => 'admin',
            'status' => 'active',
            'business_id' => $business->id,
        ]);

        $salesperson = User::factory()->create([
            'email' => 'dash-sales-' . Str::lower(Str::random(6)) . '@example.com',
            'password' => Hash::make('Secret@123'),
            'role' => 'salesperson',
            'status' => 'active',
            'business_id' => $business->id,
        ]);

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('role', 'admin')
            ->assertJsonStructure([
                'role',
                'stats' => [
                    'today_sales',
                    'today_credit_sales',
                    'today_seller_commission',
                    'today_expenses',
                    'total_stock',
                    'total_cost_inventory',
                    'low_stock_count',
                    'total_staffs_count',
                    'monthly_sales',
                    'yearly_sales',
                ],
                'top_products',
                'recent_sales',
                'recent_purchases',
                'low_stock_items',
            ]);

        Sanctum::actingAs($salesperson);
        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('role', 'salesperson')
            ->assertJsonStructure([
                'role',
                'stats' => [
                    'total_assigned_quantity',
                    'total_sold_quantity',
                    'total_remaining_quantity',
                    'today_sales',
                    'total_credit_sales',
                    'monthly_sales',
                    'commission_rate',
                ],
                'assignments',
                'available_products',
                'recent_sales',
            ]);
    }
}
