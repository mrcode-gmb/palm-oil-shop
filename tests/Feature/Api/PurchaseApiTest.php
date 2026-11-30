<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PurchaseApiTest extends TestCase
{
    use DatabaseTransactions;

    public function test_admin_can_create_and_restock_purchase_and_debit_wallet(): void
    {
        $business = Business::create([
            'name' => 'Purchase Test ' . Str::random(5),
            'slug' => 'purchase-test-' . Str::lower(Str::random(8)),
            'status' => 'active',
        ]);

        $wallet = Wallet::create([
            'business_id' => $business->id,
            'balance' => 100000,
            'currency' => 'NGN',
            'status' => 'active',
        ]);

        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
            'business_id' => $business->id,
        ]);

        $product = Product::create([
            'business_id' => $business->id,
            'name' => 'Oil Jerrycan',
            'unit_type' => 'Customize',
            'current_stock' => 0,
            'low_stock' => 5,
        ]);

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/purchases', [
            'product_id' => $product->id,
            'supplier_name' => 'Kano Oil Mill',
            'quantity' => 10,
            'buying_price_per_unit' => 2000,
            'purchase_date' => now()->toDateString(),
        ])->assertCreated();

        $wallet->refresh();
        $product->refresh();
        $this->assertSame(80000.0, (float) $wallet->balance);
        $this->assertSame(10.0, (float) $product->current_stock);

        $purchase = Purchase::where('business_id', $business->id)->firstOrFail();

        $this->postJson("/api/v1/purchases/{$purchase->id}/restock", [
            'supplier_name' => 'Kano Oil Mill',
            'quantity' => 5,
            'buying_price_per_unit' => 2000,
            'purchase_date' => now()->toDateString(),
        ])->assertCreated();

        $wallet->refresh();
        $purchase->refresh();
        $this->assertSame(70000.0, (float) $wallet->balance);
        $this->assertSame(15.0, (float) $purchase->quantity);

        $this->getJson('/api/v1/purchases')
            ->assertOk()
            ->assertJsonCount(2, 'purchases');
    }
}
