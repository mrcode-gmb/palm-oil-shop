<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Expenses;
use App\Models\Sale;
use App\Models\Wallet;
use App\Traits\BusinessScoped;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ExpenseController extends Controller
{
    use BusinessScoped;

    public function index(Request $request): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can access expenses.'], 403);
        }

        $query = $this->scopeToCurrentBusiness(Expenses::class)
            ->with('user')
            ->when($request->filled('start_date'), fn ($q) => $q->whereDate('created_at', '>=', $request->input('start_date')))
            ->when($request->filled('end_date'), fn ($q) => $q->whereDate('created_at', '<=', $request->input('end_date')))
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%' . $request->input('search') . '%'))
            ->latest();

        $expenses = $query->get();

        return response()->json([
            'total_amount' => (float) $expenses->sum('amount'),
            'expenses' => $expenses->map(fn ($e) => [
                'id' => $e->id,
                'name' => $e->name,
                'amount' => (float) $e->amount,
                'date' => $e->date,
                'notes' => $e->notes,
                'user_name' => $e->user?->name ?? 'N/A',
                'created_at' => optional($e->created_at)->format('Y-m-d'),
            ])->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can create expenses.'], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:0'],
            'date' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        $todayProfit = (float) $this->scopeToCurrentBusiness(Sale::class)
            ->whereDate('sale_date', Carbon::today())
            ->sum('net_profit_per_unit');

        $data = $this->addBusinessId([
            'user_id' => auth()->id(),
            'name' => $validated['name'],
            'today_profit' => $todayProfit,
            'amount' => $validated['amount'],
            'today_net_profit' => $todayProfit - (float) $validated['amount'],
            'date' => $validated['date'],
            'notes' => $validated['notes'] ?? null,
        ]);

        $expense = DB::transaction(function () use ($data) {
            $expense = Expenses::create($data);
            $wallet = $this->lockBusinessWallet();

            $this->recordWalletMovement(
                $wallet,
                (float) $expense->amount,
                'debit',
                'Expense recorded: ' . $expense->name,
                [
                    'expense_id' => $expense->id,
                    'expense_name' => $expense->name,
                    'expense_date' => $expense->date,
                ]
            );

            return $expense;
        });

        return response()->json([
            'message' => 'Expense recorded successfully.',
            'expense' => $expense,
        ], 201);
    }

    public function update(Request $request, Expenses $expense): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can update expenses.'], 403);
        }

        $this->ensureBusinessOwnership($expense);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:0'],
            'date' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        DB::transaction(function () use ($validated, $expense) {
            $lockedExpense = $this->scopeToCurrentBusiness(Expenses::class)
                ->whereKey($expense->id)
                ->lockForUpdate()
                ->firstOrFail();

            $oldAmount = (float) $lockedExpense->amount;
            $newAmount = (float) $validated['amount'];
            $amountDelta = $newAmount - $oldAmount;

            $lockedExpense->update([
                'name' => $validated['name'],
                'amount' => $newAmount,
                'today_net_profit' => (float) ($lockedExpense->today_profit ?? 0) - $newAmount,
                'date' => $validated['date'],
                'notes' => $validated['notes'] ?? null,
            ]);

            if ($amountDelta == 0.0) {
                return;
            }

            $wallet = $this->lockBusinessWallet();
            $this->recordWalletMovement(
                $wallet,
                abs($amountDelta),
                $amountDelta > 0 ? 'debit' : 'credit',
                $amountDelta > 0
                    ? 'Expense update adjustment (increase)'
                    : 'Expense update adjustment (refund)',
                ['expense_id' => $lockedExpense->id]
            );
        });

        return response()->json(['message' => 'Expense updated successfully.']);
    }

    public function destroy(Expenses $expense): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can delete expenses.'], 403);
        }

        $this->ensureBusinessOwnership($expense);

        DB::transaction(function () use ($expense) {
            $lockedExpense = $this->scopeToCurrentBusiness(Expenses::class)
                ->whereKey($expense->id)
                ->lockForUpdate()
                ->firstOrFail();

            $wallet = $this->lockBusinessWallet();
            $this->recordWalletMovement(
                $wallet,
                (float) $lockedExpense->amount,
                'credit',
                'Expense deletion refund',
                ['expense_id' => $lockedExpense->id]
            );

            $lockedExpense->delete();
        });

        return response()->json(['message' => 'Expense deleted successfully.']);
    }

    private function lockBusinessWallet(): Wallet
    {
        $businessId = $this->getBusinessId();

        $wallet = Wallet::where('business_id', $businessId)->lockForUpdate()->first();
        if ($wallet) {
            return $wallet;
        }

        $wallet = Wallet::create([
            'business_id' => $businessId,
            'balance' => 0,
            'currency' => 'NGN',
            'status' => 'active',
        ]);

        return Wallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();
    }

    private function recordWalletMovement(Wallet $wallet, float $amount, string $type, string $description, array $metadata = []): void
    {
        if ($amount <= 0) {
            return;
        }

        $wallet->transactions()->create([
            'wallet_id' => $wallet->id,
            'business_id' => $wallet->business_id,
            'amount' => $amount,
            'type' => $type,
            'reference' => 'EXPENSE-' . strtoupper(Str::random(10)),
            'description' => $description,
            'status' => 'completed',
            'metadata' => $metadata,
        ]);

        $wallet->balance += $type === 'credit' ? $amount : -$amount;
        $wallet->last_transaction_at = now();
        $wallet->save();
    }
}
