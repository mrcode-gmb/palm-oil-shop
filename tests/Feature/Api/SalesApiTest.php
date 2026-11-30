<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\Creditor;
use App\Models\Product;
use App\Models\ProductAssignment;
use App\Models\Purchase;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SalesApiTest extends TestCase
{
    use DatabaseTransactions;

    public function test_salesperson_can_record_cash_and_credit_sales_from_assignment(): void
    {
        $business = Business::create([
            'name' => 'Sales Test ' . Str::random(5),
            'slug' => 'sales-test-' . Str::lower(Str::random(8)),
            'status' => 'active',
        ]);

        $wallet = Wallet::create([
            'business_id' => $business->id,
            'balance' => 0,
            'currency' => 'NGN',
            'status' => 'active',
        ]);

        $salesperson = User::factory()->create([
            'role' => 'salesperson',
            'status' => 'active',
            'business_id' => $business->id,
        ]);

        $product = Product::create([
            'business_id' => $business->id,
            'name' => 'Palm Oil 25L',
            'unit_type' => 'Customize',
            'current_stock' => 20,
            'low_stock' => 5,
        ]);

        $purchase = Purchase::create([
            'business_id' => $business->id,
            'product_id' => $product->id,
            'user_id' => $salesperson->id,
            'supplier_name' => 'Mill',
            'quantity' => 0,
            'purchase_price' => 2000,
            'total_cost' => 40000,
            'selling_price' => 0,
            'purchase_date' => now()->toDateString(),
        ]);

        $assignment = ProductAssignment::create([
            'business_id' => $business->id,
            'user_id' => $salesperson->id,
            'purchase_id' => $purchase->id,
            'assigned_quantity' => 20,
            'expected_selling_price' => 2500,
            'commission_rate' => 100,
            'status' => 'assigned',
            'assigned_date' => now(),
        ]);

        $creditor = Creditor::create([
            'business_id' => $business->id,
            'user_id' => $salesperson->id,
            'name' => 'Alhaji Musa',
            'phone' => '08012345678',
            'balance' => 0,
        ]);

        Sanctum::actingAs($salesperson);

        $this->getJson('/api/v1/sales/form-data')
            ->assertOk()
            ->assertJsonPath('role', 'salesperson')
            ->assertJsonCount(1, 'items')
            ->assertJsonCount(1, 'creditors');

        // Cash sale
        $this->postJson('/api/v1/sales', [
            'products' => [
                [
                    'product_id' => $purchase->id,
                    'assignment_id' => $assignment->id,
                    'quantity' => 4,
                    'selling_price' => 2500,
                ],
            ],
            'customer_name' => 'Walk-in',
            'payment_type' => 'cash',
        ])->assertCreated();

        // Credit sale with partial payment
        $this->postJson('/api/v1/sales', [
            'products' => [
                [
                    'product_id' => $purchase->id,
                    'assignment_id' => $assignment->id,
                    'quantity' => 2,
                    'selling_price' => 2500,
                ],
            ],
            'payment_type' => 'credit',
            'creditor_id' => $creditor->id,
            'amount_paid' => 1500,
        ])->assertCreated();

        $wallet->refresh();
        $creditor->refresh();
        $assignment->refresh();

        $this->assertSame(11500.0, (float) $wallet->balance);
        $this->assertSame(3500.0, (float) $creditor->balance);
        $this->assertSame(6.0, (float) $assignment->sold_quantity);

        $this->getJson('/api/v1/sales')
            ->assertOk()
            ->assertJsonPath('summary.count', 2);
    }
}
