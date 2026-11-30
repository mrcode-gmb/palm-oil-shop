<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Creditor;
use App\Models\ProductAssignment;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\User;
use App\Models\Wallet;
use App\Traits\BusinessScoped;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SalesController extends Controller
{
    use BusinessScoped;

    public function index(Request $request): JsonResponse
    {
        $user = auth()->user();
        $query = $this->scopeToCurrentBusiness(Sale::class)
            ->with(['purchase.product', 'user', 'assignment', 'creditor']);

        if ($request->filled('start_date')) {
            $query->whereDate('sale_date', '>=', $request->input('start_date'));
        }
        if ($request->filled('end_date')) {
            $query->whereDate('sale_date', '<=', $request->input('end_date'));
        }
        if ($request->filled('payment_type') && $request->input('payment_type') !== 'all') {
            $query->where('payment_type', $request->input('payment_type'));
        }

        if ($user->isAdmin() && $request->filled('user_id')) {
            $query->where('user_id', $request->input('user_id'));
        } elseif ($user->isSalesperson()) {
            $query->where('user_id', $user->id);
        }

        $paymentSummary = (clone $query)
            ->selectRaw('payment_type, count(*) as count, sum(total_amount) as total')
            ->groupBy('payment_type')
            ->get()
            ->map(fn ($row) => [
                'payment_type' => $row->payment_type,
                'count' => (int) $row->count,
                'total' => (float) $row->total,
            ])->values();

        $totalSales = (float) (clone $query)->sum('total_amount');
        $totalProfit = (float) (clone $query)->sum('profit');
        $totalCommission = (float) (clone $query)->sum('seller_profit_per_unit');

        $sales = $query->orderByDesc('created_at')->get()->map(fn ($s) => $this->formatSale($s))->values();

        $salespeople = $user->isAdmin()
            ? $this->scopeToCurrentBusiness(User::class)
                ->where('role', 'salesperson')
                ->orderBy('name')
                ->get(['id', 'name', 'email'])
            : collect();

        return response()->json([
            'summary' => [
                'total_sales' => $totalSales,
                'total_profit' => $totalProfit,
                'total_commission' => $totalCommission,
                'count' => $sales->count(),
                'payment_summary' => $paymentSummary,
            ],
            'salespeople' => $salespeople,
            'sales' => $sales,
        ]);
    }

    public function formData(): JsonResponse
    {
        $user = auth()->user();
        $businessId = $this->getBusinessId();

        $creditors = Creditor::where('business_id', $businessId)
            ->where('user_id', $user->id)
            ->orderBy('name')
            ->get(['id', 'name', 'phone', 'balance']);

        if ($user->isAdmin()) {
            $batches = $this->scopeToCurrentBusiness(Purchase::class)
                ->with('product')
                ->where('quantity', '>', 0)
                ->orderBy('id')
                ->get()
                ->map(fn ($p) => [
                    'purchase_id' => $p->id,
                    'assignment_id' => null,
                    'product_name' => $p->product?->name ?? 'N/A',
                    'supplier_name' => $p->supplier_name,
                    'available_quantity' => (float) $p->quantity,
                    'min_price' => (float) $p->purchase_price,
                    'suggested_price' => (float) $p->purchase_price,
                    'sale_prices' => [],
                ])->values();

            return response()->json([
                'role' => 'admin',
                'items' => $batches,
                'creditors' => $creditors,
            ]);
        }

        $assignments = $user->activeAssignments()
            ->with(['purchase.product', 'salePrices', 'collectionHistories'])
            ->get()
            ->filter(fn ($a) => (float) $a->remaining_quantity > 0)
            ->values()
            ->map(fn ($a) => [
                'purchase_id' => $a->purchase_id,
                'assignment_id' => $a->id,
                'product_name' => $a->purchase?->product?->name ?? 'N/A',
                'supplier_name' => $a->purchase?->supplier_name ?? '',
                'available_quantity' => (float) $a->remaining_quantity,
                'min_price' => (float) ($a->purchase?->purchase_price ?? 0),
                'suggested_price' => (float) $a->expected_selling_price,
                'sale_prices' => $a->salePrices->map(fn ($sp) => [
                    'customer_type' => $sp->customer_type,
                    'sale_price' => (float) $sp->sale_price,
                ])->values(),
            ]);

        return response()->json([
            'role' => 'salesperson',
            'items' => $assignments,
            'creditors' => $creditors,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $businessId = $this->getBusinessId();
        $validated = $request->validate([
            'products' => ['required', 'array', 'min:1'],
            'products.*.product_id' => [
                'required',
                Rule::exists('purchases', 'id')->where(fn ($q) => $q->where('business_id', $businessId)),
            ],
            'products.*.assignment_id' => ['nullable', 'exists:product_assignments,id'],
            'products.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'products.*.selling_price' => ['required', 'numeric', 'min:0.01'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:20'],
            'payment_type' => ['required', 'in:cash,bank_transfer,pos,mobile_money,credit'],
            'creditor_id' => [
                'nullable',
                'required_if:payment_type,credit',
                Rule::exists('creditors', 'id')->where(fn ($q) => $q->where('business_id', $businessId)),
            ],
            'amount_paid' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
        ]);

        $user = auth()->user();
        $createdSales = [];

        DB::transaction(function () use ($validated, $user, $businessId, &$createdSales) {
            $totalSaleAmount = 0.0;

            foreach ($validated['products'] as $productData) {
                $assignment = null;
                if ($user->isSalesperson()) {
                    $assignment = ProductAssignment::where('id', $productData['assignment_id'] ?? 0)
                        ->where('business_id', $businessId)
                        ->where('user_id', $user->id)
                        ->where('purchase_id', $productData['product_id'])
                        ->whereIn('status', ['assigned', 'in_progress'])
                        ->lockForUpdate()
                        ->first();

                    if (! $assignment || (float) $assignment->remaining_quantity < (float) $productData['quantity']) {
                        throw ValidationException::withMessages([
                            'products' => 'Invalid assignment or insufficient assigned stock for a product.',
                        ]);
                    }
                }

                $product = $this->scopeToCurrentBusiness(Purchase::class)
                    ->whereKey($productData['product_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($user->isAdmin() && (float) $product->quantity < (float) $productData['quantity']) {
                    throw ValidationException::withMessages([
                        'products' => 'Insufficient stock for ' . ($product->product?->name ?? 'product') . '.',
                    ]);
                }

                if ((float) $productData['selling_price'] < (float) $product->purchase_price) {
                    throw ValidationException::withMessages([
                        'products' => 'Selling price cannot be less than purchase price (' . $product->purchase_price . ').',
                    ]);
                }

                $qty = (float) $productData['quantity'];
                $sellingPrice = (float) $productData['selling_price'];
                $totalAmount = $sellingPrice * $qty;
                $totalCost = (float) $product->purchase_price * $qty;
                $profit = $totalAmount - $totalCost;

                $sellerProfit = 0.0;
                if ($assignment && isset($assignment->commission_rate)) {
                    $sellerProfit = (float) $assignment->commission_rate * $qty;
                }
                $netProfit = $profit - $sellerProfit;

                $sale = Sale::create([
                    'business_id' => $businessId,
                    'purchase_id' => $product->id,
                    'user_id' => $user->id,
                    'unique_id' => 'SALE-' . strtoupper(Str::random(8)) . '-' . now()->format('Ymd'),
                    'assignment_id' => $assignment?->id,
                    'quantity' => $qty,
                    'selling_price_per_unit' => $sellingPrice,
                    'cost_price_per_unit' => $product->purchase_price,
                    'total_amount' => $totalAmount,
                    'total_cost' => $totalCost,
                    'profit' => $profit,
                    'seller_profit_per_unit' => $sellerProfit,
                    'net_profit_per_unit' => $netProfit,
                    'customer_name' => $validated['customer_name'] ?? null,
                    'customer_phone' => $validated['customer_phone'] ?? null,
                    'payment_type' => $validated['payment_type'],
                    'sale_status' => 'completed',
                    'sale_date' => now(),
                    'notes' => $validated['notes'] ?? null,
                    'creditor_id' => $validated['payment_type'] === 'credit' ? $validated['creditor_id'] : null,
                    'amount_paid' => $validated['amount_paid'] ?? 0,
                ]);

                $createdSales[] = $sale;
                $totalSaleAmount += $totalAmount;

                if ($assignment) {
                    $assignment->increment('sold_quantity', $qty);
                    $assignment->increment('actual_total_sales', $totalAmount);
                } else {
                    $product->decrement('quantity', $qty);
                }
            }

            $wallet = $this->lockBusinessWallet($businessId);
            $amountPaid = (float) ($validated['amount_paid'] ?? 0);

            if ($validated['payment_type'] !== 'credit') {
                $wallet->credit($totalSaleAmount, 'Payment for multiple sales');
            } else {
                if ($amountPaid > $totalSaleAmount) {
                    throw ValidationException::withMessages([
                        'amount_paid' => 'Amount paid cannot exceed total sale amount.',
                    ]);
                }
                if ($amountPaid > 0) {
                    $wallet->credit($amountPaid, 'Partial payment for multiple credit sales');
                }
                $creditor = Creditor::where('business_id', $businessId)
                    ->whereKey($validated['creditor_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                $creditAmount = $totalSaleAmount - $amountPaid;
                if ($creditAmount > 0) {
                    $creditor->balance += $creditAmount;
                    $creditor->save();
                    $creditor->transactions()->create([
                        'type' => 'debit',
                        'amount' => $creditAmount,
                        'description' => 'Multiple sales on credit',
                        'running_balance' => $creditor->balance,
                    ]);
                }
            }
        });

        $formatted = collect($createdSales)->map(function (Sale $sale) {
            $sale->load(['purchase.product', 'user', 'assignment', 'creditor']);
            return $this->formatSale($sale);
        })->values();

        return response()->json([
            'message' => 'Sale recorded successfully.',
            'sales' => $formatted,
        ], 201);
    }

    public function show(Sale $sale): JsonResponse
    {
        $this->ensureBusinessOwnership($sale);
        if (auth()->user()->isSalesperson() && $sale->user_id !== auth()->id()) {
            return response()->json(['message' => 'Unauthorized access to this sale.'], 403);
        }

        $sale->load(['purchase.product', 'user', 'assignment', 'creditor', 'business']);

        return response()->json([
            'sale' => $this->formatSale($sale),
            'business' => $sale->business ? [
                'name' => $sale->business->name,
                'phone' => $sale->business->phone,
                'address' => $sale->business->address,
            ] : null,
        ]);
    }

    public function update(Request $request, Sale $sale): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only administrators can edit sales.'], 403);
        }

        $this->ensureBusinessOwnership($sale);

        $validated = $request->validate([
            'quantity' => ['required', 'numeric', 'min:0.01'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:20'],
            'notes' => ['nullable', 'string'],
        ]);

        $validatedQuantity = (float) $validated['quantity'];

        $updated = DB::transaction(function () use ($sale, $validated, $validatedQuantity) {
            $lockedSale = $this->scopeToCurrentBusiness(Sale::class)
                ->whereKey($sale->id)
                ->lockForUpdate()
                ->firstOrFail();

            $purchase = $this->scopeToCurrentBusiness(Purchase::class)
                ->whereKey($lockedSale->purchase_id)
                ->lockForUpdate()
                ->firstOrFail();

            $assignment = null;
            if ($lockedSale->assignment_id) {
                $assignment = $this->scopeToCurrentBusiness(ProductAssignment::class)
                    ->whereKey($lockedSale->assignment_id)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            $oldQuantity = (float) $lockedSale->quantity;
            $sellingPricePerUnit = (float) $lockedSale->selling_price_per_unit;
            $costPricePerUnit = (float) $purchase->purchase_price;
            $totalAmount = $sellingPricePerUnit * $validatedQuantity;
            $totalCost = $costPricePerUnit * $validatedQuantity;
            $profit = $totalAmount - $totalCost;

            if ($assignment) {
                $totalCollected = (float) $assignment->collectionHistories()->sum('collected_quantity');
                $revertedSoldQty = max(0, (float) $assignment->sold_quantity - $oldQuantity);
                $revertedActualSales = max(0, (float) $assignment->actual_total_sales - (float) $lockedSale->total_amount);
                $availableAfterRevert = max(0, (float) $assignment->assigned_quantity - $revertedSoldQty - $totalCollected);

                if ($validatedQuantity > $availableAfterRevert) {
                    throw ValidationException::withMessages([
                        'quantity' => "Insufficient assignment stock available. Maximum: {$availableAfterRevert}",
                    ]);
                }

                $sellerProfit = (float) ($assignment->commission_rate ?? 0) * $validatedQuantity;
                $assignment->update([
                    'sold_quantity' => $revertedSoldQty + $validatedQuantity,
                    'actual_total_sales' => $revertedActualSales + $totalAmount,
                ]);
            } else {
                $availableAfterRevert = (float) $purchase->quantity + $oldQuantity;
                if ($validatedQuantity > $availableAfterRevert) {
                    throw ValidationException::withMessages([
                        'quantity' => "Insufficient stock available. Maximum: {$availableAfterRevert}",
                    ]);
                }

                $sellerProfit = 0.0;
                $purchase->update([
                    'quantity' => $availableAfterRevert - $validatedQuantity,
                ]);
            }

            $lockedSale->update([
                'quantity' => $validatedQuantity,
                'cost_price_per_unit' => $costPricePerUnit,
                'total_amount' => $totalAmount,
                'total_cost' => $totalCost,
                'profit' => $profit,
                'seller_profit_per_unit' => $sellerProfit,
                'net_profit_per_unit' => $profit - $sellerProfit,
                'customer_name' => $validated['customer_name'] ?? null,
                'customer_phone' => $validated['customer_phone'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]);

            return $lockedSale;
        });

        $updated->load(['purchase.product', 'user', 'assignment', 'creditor']);

        return response()->json([
            'message' => 'Sale updated successfully.',
            'sale' => $this->formatSale($updated),
        ]);
    }

    public function destroy(Sale $sale): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only administrators can delete sales.'], 403);
        }

        $this->ensureBusinessOwnership($sale);

        DB::transaction(function () use ($sale) {
            $lockedSale = $this->scopeToCurrentBusiness(Sale::class)
                ->whereKey($sale->id)
                ->lockForUpdate()
                ->firstOrFail();

            $purchase = $this->scopeToCurrentBusiness(Purchase::class)
                ->whereKey($lockedSale->purchase_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedSale->assignment_id) {
                $assignment = $this->scopeToCurrentBusiness(ProductAssignment::class)
                    ->whereKey($lockedSale->assignment_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $assignment->update([
                    'sold_quantity' => max(0, (float) $assignment->sold_quantity - (float) $lockedSale->quantity),
                    'actual_total_sales' => max(0, (float) $assignment->actual_total_sales - (float) $lockedSale->total_amount),
                ]);
            } else {
                $purchase->increment('quantity', (float) $lockedSale->quantity);
            }

            $lockedSale->delete();
        });

        return response()->json(['message' => 'Sale deleted successfully.']);
    }

    private function formatSale(Sale $s): array
    {
        return [
            'id' => $s->id,
            'unique_id' => $s->unique_id,
            'purchase_id' => $s->purchase_id,
            'assignment_id' => $s->assignment_id,
            'product_name' => $s->purchase?->product?->name ?? 'N/A',
            'seller_name' => $s->user?->name ?? 'N/A',
            'quantity' => (float) $s->quantity,
            'selling_price_per_unit' => (float) $s->selling_price_per_unit,
            'cost_price_per_unit' => (float) $s->cost_price_per_unit,
            'total_amount' => (float) $s->total_amount,
            'profit' => (float) $s->profit,
            'commission' => (float) ($s->seller_profit_per_unit ?? 0),
            'customer_name' => $s->customer_name,
            'customer_phone' => $s->customer_phone,
            'payment_type' => $s->payment_type,
            'creditor_name' => $s->creditor?->name,
            'amount_paid' => (float) ($s->amount_paid ?? 0),
            'sale_status' => $s->sale_status,
            'sale_date' => optional($s->sale_date)->format('Y-m-d'),
            'notes' => $s->notes,
        ];
    }

    private function lockBusinessWallet(int $businessId): Wallet
    {
        $wallet = Wallet::where('business_id', $businessId)->lockForUpdate()->first();
        if ($wallet) {
            return $wallet;
        }

        $created = Wallet::create([
            'business_id' => $businessId,
            'balance' => 0,
            'currency' => 'NGN',
            'status' => 'active',
        ]);

        return Wallet::whereKey($created->id)->lockForUpdate()->firstOrFail();
    }
}
