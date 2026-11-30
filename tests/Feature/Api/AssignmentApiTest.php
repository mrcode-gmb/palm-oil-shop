<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AssignmentApiTest extends TestCase
{
    use DatabaseTransactions;

    public function test_admin_can_assign_product_with_tiers_and_collect_return(): void
    {
        $business = Business::create([
            'name' => 'Assign Test ' . Str::random(5),
            'slug' => 'assign-test-' . Str::lower(Str::random(8)),
            'status' => 'active',
        ]);

        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
            'business_id' => $business->id,
        ]);

        $salesperson = User::factory()->create([
            'role' => 'salesperson',
            'status' => 'active',
            'business_id' => $business->id,
        ]);

        $product = Product::create([
            'business_id' => $business->id,
            'name' => 'Palm Oil Keg',
            'unit_type' => 'Customize',
            'current_stock' => 50,
            'low_stock' => 5,
        ]);

        $purchase = Purchase::create([
            'business_id' => $business->id,
            'product_id' => $product->id,
            'user_id' => $admin->id,
            'supplier_name' => 'Mill Co',
            'quantity' => 50,
            'purchase_price' => 3000,
            'total_cost' => 150000,
            'selling_price' => 0,
            'purchase_date' => now()->toDateString(),
        ]);

        Sanctum::actingAs($admin);

        $createRes = $this->postJson('/api/v1/assignments', [
            'user_id' => $salesperson->id,
            'purchase_id' => $purchase->id,
            'assigned_quantity' => 20,
            'expected_selling_price' => 3800,
            'commission_rate' => 100,
            'sale_prices' => [
                ['customer_type' => 'Dealer', 'sale_price' => 3600],
                ['customer_type' => 'Consumer', 'sale_price' => 4000],
            ],
        ])->assertCreated();

        $assignmentId = $createRes->json('assignment.id');
        $purchase->refresh();
        $this->assertSame(30.0, (float) $purchase->quantity);

        $this->getJson('/api/v1/assignments')
            ->assertOk()
            ->assertJsonPath('summary.total_assignments', 1)
            ->assertJsonPath('summary.active_assignments', 1);

        $this->postJson("/api/v1/assignments/{$assignmentId}/collect-return", [
            'returned_quantity' => 20,
            'notes' => 'Returned unsold stock',
        ])->assertOk()
            ->assertJsonPath('assignment.status', 'completed')
            ->assertJsonPath('assignment.remaining_quantity', 0);

        $purchase->refresh();
        $this->assertSame(50.0, (float) $purchase->quantity);
    }
}
