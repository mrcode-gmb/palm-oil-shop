<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Rebate;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InventoryAndRebateApiTest extends TestCase
{
    use DatabaseTransactions;

    public function test_admin_can_manage_products_adjust_stock_and_record_rebates(): void
    {
        $business = Business::create([
            'name' => 'Inv Test ' . Str::random(5),
            'slug' => 'inv-test-' . Str::lower(Str::random(8)),
            'status' => 'active',
        ]);

        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
            'business_id' => $business->id,
        ]);

        Sanctum::actingAs($admin);

        $createRes = $this->postJson('/api/v1/inventory/products', [
            'name' => 'Palm Oil 25L',
            'unit_type' => 'Customize',
            'low_stock' => 5,
            'description' => 'Test drum',
        ])->assertCreated();

        $productId = $createRes->json('product.id');

        $purchase = Purchase::create([
            'business_id' => $business->id,
            'product_id' => $productId,
            'user_id' => $admin->id,
            'supplier_name' => 'Test Supplier',
            'quantity' => 20,
            'purchase_price' => 1500,
            'total_cost' => 30000,
            'selling_price' => 0,
            'purchase_date' => now()->toDateString(),
        ]);

        $this->getJson('/api/v1/inventory')
            ->assertOk()
            ->assertJsonPath('role', 'admin')
            ->assertJsonCount(1, 'batches')
            ->assertJsonCount(1, 'products');

        $this->postJson("/api/v1/inventory/{$purchase->id}/adjust-stock", [
            'adjustment' => 5,
            'reason' => 'Stock audit correction',
        ])->assertOk()->assertJsonPath('quantity', 25);

        $rebateRes = $this->postJson('/api/v1/rebates', [
            'purchase_id' => $purchase->id,
            'quantity' => 3,
            'note' => 'Supplier bonus',
        ])->assertCreated();

        $purchase->refresh();
        $this->assertSame(28.0, (float) $purchase->quantity);

        $rebateId = $rebateRes->json('rebate.id');
        $this->deleteJson("/api/v1/rebates/{$rebateId}")->assertOk();

        $purchase->refresh();
        $this->assertSame(25.0, (float) $purchase->quantity);
    }

    public function test_salesperson_cannot_create_products_or_rebates(): void
    {
        $business = Business::create([
            'name' => 'Sales Inv ' . Str::random(5),
            'slug' => 'sales-inv-' . Str::lower(Str::random(8)),
            'status' => 'active',
        ]);

        $salesperson = User::factory()->create([
            'role' => 'salesperson',
            'status' => 'active',
            'business_id' => $business->id,
        ]);

        Sanctum::actingAs($salesperson);

        $this->getJson('/api/v1/inventory')
            ->assertOk()
            ->assertJsonPath('role', 'salesperson');

        $this->postJson('/api/v1/inventory/products', [
            'name' => 'Blocked',
            'unit_type' => 'Customize',
            'low_stock' => 5,
        ])->assertForbidden();

        $this->getJson('/api/v1/rebates')->assertForbidden();
    }
}
