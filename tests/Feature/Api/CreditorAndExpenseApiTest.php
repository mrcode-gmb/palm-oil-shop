<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\Creditor;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CreditorAndExpenseApiTest extends TestCase
{
    use DatabaseTransactions;

    public function test_admin_can_manage_expenses_and_creditors_with_wallet_updates(): void
    {
        $business = Business::create([
            'name' => 'Fin Test ' . Str::random(5),
            'slug' => 'fin-test-' . Str::lower(Str::random(8)),
            'status' => 'active',
        ]);

        $wallet = Wallet::create([
            'business_id' => $business->id,
            'balance' => 50000,
            'currency' => 'NGN',
            'status' => 'active',
        ]);

        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
            'business_id' => $business->id,
        ]);

        Sanctum::actingAs($admin);

        // Expense debit
        $expRes = $this->postJson('/api/v1/expenses', [
            'name' => 'Fuel',
            'amount' => 5000,
            'date' => now()->toDateString(),
        ])->assertCreated();

        $wallet->refresh();
        $this->assertSame(45000.0, (float) $wallet->balance);

        // Delete expense refunds wallet
        $expId = $expRes->json('expense.id');
        $this->deleteJson("/api/v1/expenses/{$expId}")->assertOk();
        $wallet->refresh();
        $this->assertSame(50000.0, (float) $wallet->balance);

        // Creditor repayment credits wallet
        $creditor = Creditor::create([
            'business_id' => $business->id,
            'user_id' => $admin->id,
            'name' => 'Buyer A',
            'balance' => 10000,
        ]);

        $this->postJson("/api/v1/creditors/{$creditor->id}/payments", [
            'amount' => 4000,
            'description' => 'Part payment',
        ])->assertOk()->assertJsonPath('balance', 6000);

        $wallet->refresh();
        $this->assertSame(54000.0, (float) $wallet->balance);
    }
}
