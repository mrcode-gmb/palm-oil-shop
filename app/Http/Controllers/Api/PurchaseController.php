<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseHistory;
use App\Models\Wallet;
use App\Traits\BusinessScoped;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PurchaseController extends Controller
{
    use BusinessScoped;

    public function index(Request $request): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can access purchases.'], 403);
        }

        $query = $this->scopeToCurrentBusiness(PurchaseHistory::class)->with(['product', 'user']);

        if ($request->filled('start_date')) {
            $query->whereDate('purchase_date', '>=', $request->input('start_date'));
        }
        if ($request->filled('end_date')) {
            $query->whereDate('purchase_date', '<=', $request->input('end_date'));
        }
        if ($request->filled('product_id')) {
            $query->where('product_id', $request->input('product_id'));
        }

        $histories = $query->orderByDesc('created_at')->get()->map(fn ($h) => [
            'id' => $h->id,
            'product_id' => $h->product_id,
            'product_name' => $h->product?->name ?? 'N/A',
            'supplier_name' => $h->supplier_name,
            'supplier_phone' => $h->supplier_phone,
            'quantity' => (float) $h->quantity,
            'purchase_price' => (float) $h->purchase_price,
            'total_cost' => (float) $h->total_cost,
            'seller_profit' => (float) ($h->seller_profit ?? 0),
            'purchase_date' => optional($h->purchase_date)->format('Y-m-d'),
            'notes' => $h->notes,
            'user_name' => $h->user?->name ?? 'N/A',
        ])->values();

        $products = $this->scopeToCurrentBusiness(Product::class)
            ->orderBy('name')
            ->get(['id', 'name', 'unit_type']);

        $batches = $this->scopeToCurrentBusiness(Purchase::class)
            ->with('product')
            ->orderByDesc('id')
            ->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'product_id' => $p->product_id,
                'product_name' => $p->product?->name ?? 'N/A',
                'supplier_name' => $p->supplier_name,
                'quantity' => (float) $p->quantity,
                'purchase_price' => (float) $p->purchase_price,
            ])->values();

        return response()->json([
            'purchases' => $histories,
            'products' => $products,
            'batches' => $batches,
        ]);
    }

    public function show(PurchaseHistory $purchase): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can view purchase details.'], 403);
        }

        $this->ensureBusinessOwnership($purchase);
        $purchase->load(['product', 'user']);

        $matchingBatch = $this->getMatchingPurchase($purchase);
        $supplierPurchases = $this->scopeToCurrentBusiness(PurchaseHistory::class)
            ->with('product')
            ->where('supplier_name', $purchase->supplier_name)
            ->where('id', '!=', $purchase->id)
            ->orderByDesc('purchase_date')
            ->limit(5)
            ->get()
            ->map(fn ($sp) => [
                'id' => $sp->id,
                'product_id' => $sp->product_id,
                'product_name' => $sp->product?->name ?? 'N/A',
                'supplier_name' => $sp->supplier_name,
                'quantity' => (float) $sp->quantity,
                'purchase_price' => (float) $sp->purchase_price,
                'total_cost' => (float) $sp->total_cost,
                'purchase_date' => optional($sp->purchase_date)->format('Y-m-d'),
            ])->values();

        return response()->json([
            'purchase' => [
                'id' => $purchase->id,
                'product_id' => $purchase->product_id,
                'product_name' => $purchase->product?->name ?? 'N/A',
                'unit_type' => $purchase->product?->unit_type ?? '',
                'current_stock' => (float) ($purchase->product?->current_stock ?? 0),
                'selling_price' => (float) ($purchase->product?->selling_price ?? 0),
                'supplier_name' => $purchase->supplier_name,
                'supplier_phone' => $purchase->supplier_phone,
                'quantity' => (float) $purchase->quantity,
                'purchase_price' => (float) $purchase->purchase_price,
                'total_cost' => (float) $purchase->total_cost,
                'seller_profit' => (float) ($purchase->seller_profit ?? 0),
                'purchase_date' => optional($purchase->purchase_date)->format('Y-m-d'),
                'notes' => $purchase->notes,
                'user_name' => $purchase->user?->name ?? 'N/A',
                'created_at' => optional($purchase->created_at)->format('M d, Y g:i A'),
                'updated_at' => optional($purchase->updated_at)->format('M d, Y g:i A'),
                'matching_batch_id' => $matchingBatch?->id,
            ],
            'supplier_purchases' => $supplierPurchases,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can record purchases.'], 403);
        }

        $businessId = $this->getBusinessId();
        $validated = $request->validate([
            'product_id' => [
                'required',
                Rule::exists('products', 'id')->where(fn ($q) => $q->where('business_id', $businessId)),
            ],
            'supplier_name' => ['required', 'string', 'max:255'],
            'supplier_phone' => ['nullable', 'string', 'max:20'],
            'quantity' => ['required', 'numeric', 'min:0.01'],
            'buying_price_per_unit' => ['required', 'numeric', 'min:0'],
            'selling_profit_per_unit' => ['nullable', 'numeric', 'min:0'],
            'purchase_date' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        $totalCost = (float) $validated['quantity'] * (float) $validated['buying_price_per_unit'];

        $data = $this->addBusinessId([
            'product_id' => $validated['product_id'],
            'user_id' => auth()->id(),
            'supplier_name' => $validated['supplier_name'],
            'supplier_phone' => $validated['supplier_phone'] ?? null,
            'quantity' => $validated['quantity'],
            'purchase_price' => $validated['buying_price_per_unit'],
            'total_cost' => $totalCost,
            'selling_price' => 0,
            'seller_profit' => $validated['selling_profit_per_unit'] ?? null,
            'purchase_date' => $validated['purchase_date'],
            'notes' => $validated['notes'] ?? null,
        ]);

        $result = DB::transaction(function () use ($validated, $data, $totalCost, $businessId) {
            $purchase = Purchase::create($data);
            $purchaseHistory = PurchaseHistory::create($data);

            $product = Product::whereKey($validated['product_id'])->lockForUpdate()->firstOrFail();
            $product->addStock($validated['quantity']);

            $wallet = $this->lockBusinessWallet($businessId);
            $wallet->balance -= $totalCost;
            $wallet->last_transaction_at = now();
            $wallet->save();

            $wallet->transactions()->create([
                'wallet_id' => $wallet->id,
                'business_id' => $businessId,
                'amount' => $totalCost,
                'type' => 'debit',
                'reference' => 'PURCHASE-' . strtoupper(Str::random(10)),
                'description' => 'Purchase product history',
                'status' => 'completed',
                'metadata' => array_merge($data, [
                    'purchase_id' => $purchase->id,
                    'purchase_history_id' => $purchaseHistory->id,
                ]),
            ]);

            return $purchaseHistory;
        });

        return response()->json([
            'message' => 'Purchase recorded successfully.',
            'purchase' => $result->load(['product', 'user']),
        ], 201);
    }

    public function restock(Request $request, Purchase $purchase): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can restock purchases.'], 403);
        }

        $this->ensureBusinessOwnership($purchase);

        $validated = $request->validate([
            'supplier_name' => ['required', 'string', 'max:255'],
            'supplier_phone' => ['nullable', 'string', 'max:20'],
            'quantity' => ['required', 'numeric', 'min:0.01'],
            'buying_price_per_unit' => ['nullable', 'numeric', 'min:0'],
            'selling_profit_per_unit' => ['nullable', 'numeric', 'min:0'],
            'purchase_date' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        $businessId = $this->getBusinessId();

        $history = DB::transaction(function () use ($purchase, $validated, $businessId) {
            $lockedPurchase = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();

            // Always keep existing batch purchase price during restock (cannot edit cost price).
            $unitPrice = (float) $lockedPurchase->purchase_price;
            $totalCost = (float) $validated['quantity'] * $unitPrice;

            $data = $this->addBusinessId([
                'product_id' => $lockedPurchase->product_id,
                'user_id' => auth()->id(),
                'supplier_name' => $validated['supplier_name'],
                'supplier_phone' => $validated['supplier_phone'] ?? null,
                'quantity' => $validated['quantity'],
                'purchase_price' => $unitPrice,
                'total_cost' => $totalCost,
                'selling_price' => 0,
                'seller_profit' => $validated['selling_profit_per_unit'] ?? null,
                'purchase_date' => $validated['purchase_date'],
                'notes' => $validated['notes'] ?? null,
            ]);

            $lockedPurchase->quantity += $validated['quantity'];
            $lockedPurchase->total_cost += $totalCost;
            $lockedPurchase->save();

            $purchaseHistory = PurchaseHistory::create($data);

            $product = Product::whereKey($lockedPurchase->product_id)->lockForUpdate()->firstOrFail();
            $product->addStock($validated['quantity']);

            $wallet = $this->lockBusinessWallet($businessId);
            $wallet->balance -= $totalCost;
            $wallet->last_transaction_at = now();
            $wallet->save();

            $wallet->transactions()->create([
                'wallet_id' => $wallet->id,
                'business_id' => $businessId,
                'amount' => $totalCost,
                'type' => 'debit',
                'reference' => 'PURCHASE-' . strtoupper(Str::random(10)),
                'description' => 'Purchase product history',
                'status' => 'completed',
                'metadata' => array_merge($data, [
                    'purchase_id' => $lockedPurchase->id,
                    'purchase_history_id' => $purchaseHistory->id,
                ]),
            ]);

            return $purchaseHistory;
        });

        return response()->json([
            'message' => 'Restock recorded successfully.',
            'purchase' => $history->load(['product', 'user']),
        ], 201);
    }

    public function update(Request $request, PurchaseHistory $purchase): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can update purchases.'], 403);
        }

        $this->ensureBusinessOwnership($purchase);

        $validated = $request->validate([
            'supplier_name' => ['required', 'string', 'max:255'],
            'supplier_phone' => ['nullable', 'string', 'max:20'],
            'quantity' => ['required', 'numeric', 'min:0.01'],
            'cost_price_per_unit' => ['required', 'numeric', 'min:0'],
            'purchase_date' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        DB::transaction(function () use ($validated, $purchase) {
            $lockedHistory = $this->scopeToCurrentBusiness(PurchaseHistory::class)
                ->whereKey($purchase->id)
                ->lockForUpdate()
                ->firstOrFail();

            $purchaseReal = $this->getMatchingPurchase($lockedHistory);
            if (! $purchaseReal) {
                throw ValidationException::withMessages([
                    'quantity' => 'Unable to find matching inventory record for this purchase history row.',
                ]);
            }

            $lockedPurchase = $this->scopeToCurrentBusiness(Purchase::class)
                ->whereKey($purchaseReal->id)
                ->lockForUpdate()
                ->firstOrFail();

            $product = $this->scopeToCurrentBusiness(Product::class)
                ->whereKey($lockedHistory->product_id)
                ->lockForUpdate()
                ->firstOrFail();

            $newQuantity = (float) $validated['quantity'];
            $newUnitCost = (float) $validated['cost_price_per_unit'];
            $newTotalCost = $newQuantity * $newUnitCost;

            $oldQuantity = (float) $lockedHistory->quantity;
            $oldTotalCost = (float) $lockedHistory->total_cost;
            $quantityDelta = $newQuantity - $oldQuantity;
            $walletDelta = $newTotalCost - $oldTotalCost;

            $newPurchaseQuantity = (float) $lockedPurchase->quantity + $quantityDelta;
            $newProductStock = (float) $product->current_stock + $quantityDelta;

            if ($quantityDelta < 0 && ($newPurchaseQuantity < 0 || $newProductStock < 0)) {
                throw ValidationException::withMessages([
                    'quantity' => 'Quantity update would result in negative inventory.',
                ]);
            }

            $lockedHistory->update([
                'supplier_name' => $validated['supplier_name'],
                'supplier_phone' => $validated['supplier_phone'] ?? null,
                'quantity' => $newQuantity,
                'purchase_price' => $newUnitCost,
                'total_cost' => $newTotalCost,
                'purchase_date' => $validated['purchase_date'],
                'notes' => $validated['notes'] ?? null,
            ]);

            $lockedPurchase->update([
                'supplier_name' => $validated['supplier_name'],
                'supplier_phone' => $validated['supplier_phone'] ?? null,
                'quantity' => $newPurchaseQuantity,
                'purchase_price' => $newUnitCost,
                'total_cost' => $newTotalCost,
                'purchase_date' => $validated['purchase_date'],
                'notes' => $validated['notes'] ?? null,
            ]);

            $product->update(['current_stock' => $newProductStock]);

            if ($walletDelta != 0.0) {
                $wallet = $this->lockBusinessWallet($lockedPurchase->business_id);
                $amount = abs($walletDelta);
                $type = $walletDelta > 0 ? 'debit' : 'credit';
                $wallet->balance += $walletDelta > 0 ? -$amount : $amount;
                $wallet->last_transaction_at = now();
                $wallet->save();

                $wallet->transactions()->create([
                    'wallet_id' => $wallet->id,
                    'business_id' => $lockedPurchase->business_id,
                    'amount' => $amount,
                    'type' => $type,
                    'reference' => 'PURCHASE-EDIT-' . strtoupper(Str::random(10)),
                    'description' => $walletDelta > 0
                        ? 'Purchase edit adjustment (increase)'
                        : 'Purchase edit adjustment (decrease refund)',
                    'status' => 'completed',
                    'metadata' => [
                        'purchase_id' => $lockedPurchase->id,
                        'purchase_history_id' => $lockedHistory->id,
                    ],
                ]);
            }
        });

        return response()->json(['message' => 'Purchase updated successfully.']);
    }

    public function destroy(PurchaseHistory $purchase): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can delete purchases.'], 403);
        }

        $this->ensureBusinessOwnership($purchase);

        DB::transaction(function () use ($purchase) {
            $lockedHistory = $this->scopeToCurrentBusiness(PurchaseHistory::class)
                ->whereKey($purchase->id)
                ->lockForUpdate()
                ->firstOrFail();

            $historyQuantity = (float) $lockedHistory->quantity;
            $historyTotalCost = (float) $lockedHistory->total_cost;

            $purchaseReal = $this->getMatchingPurchase($lockedHistory);
            if (
                ! $purchaseReal ||
                (float) $purchaseReal->quantity < $historyQuantity ||
                (float) $purchaseReal->total_cost < $historyTotalCost
            ) {
                $purchaseReal = $this->getFallbackInventoryPurchase($lockedHistory, $historyQuantity, $historyTotalCost);
            }

            if (! $purchaseReal) {
                throw ValidationException::withMessages([
                    'purchase' => 'Unable to find the matching inventory record for this purchase history.',
                ]);
            }

            $lockedPurchase = $this->scopeToCurrentBusiness(Purchase::class)
                ->whereKey($purchaseReal->id)
                ->lockForUpdate()
                ->firstOrFail();

            $product = $this->scopeToCurrentBusiness(Product::class)
                ->whereKey($lockedHistory->product_id)
                ->lockForUpdate()
                ->firstOrFail();

            $newPurchaseQuantity = (float) $lockedPurchase->quantity - $historyQuantity;
            $newPurchaseTotalCost = (float) $lockedPurchase->total_cost - $historyTotalCost;
            $newProductStock = (float) $product->current_stock - $historyQuantity;

            if ($newPurchaseQuantity < 0 || $newPurchaseTotalCost < 0) {
                throw ValidationException::withMessages([
                    'purchase' => 'Purchase history cannot be deleted because remaining inventory is lower than this history quantity.',
                ]);
            }

            $lockedPurchase->update([
                'quantity' => $newPurchaseQuantity,
                'total_cost' => $newPurchaseTotalCost,
            ]);
            $product->update(['current_stock' => $newProductStock]);

            if ($historyTotalCost > 0) {
                $wallet = $this->lockBusinessWallet($lockedPurchase->business_id);
                $wallet->balance += $historyTotalCost;
                $wallet->last_transaction_at = now();
                $wallet->save();

                $wallet->transactions()->create([
                    'wallet_id' => $wallet->id,
                    'business_id' => $lockedPurchase->business_id,
                    'amount' => $historyTotalCost,
                    'type' => 'credit',
                    'reference' => 'PURCHASE-DELETE-' . strtoupper(Str::random(10)),
                    'description' => 'Purchase deletion refund',
                    'status' => 'completed',
                    'metadata' => [
                        'purchase_id' => $lockedPurchase->id,
                        'purchase_history_id' => $lockedHistory->id,
                    ],
                ]);
            }

            $lockedHistory->delete();
        });

        return response()->json(['message' => 'Purchase deleted successfully.']);
    }

    private function getMatchingPurchase(PurchaseHistory $history): ?Purchase
    {
        return $this->scopeToCurrentBusiness(Purchase::class)
            ->where('created_at', $history->created_at)
            ->where('user_id', $history->user_id)
            ->where('product_id', $history->product_id)
            ->first();
    }

    private function getFallbackInventoryPurchase(PurchaseHistory $history, float $requiredQuantity, float $requiredTotalCost): ?Purchase
    {
        return $this->scopeToCurrentBusiness(Purchase::class)
            ->where('product_id', $history->product_id)
            ->when($requiredQuantity > 0, fn ($q) => $q->where('quantity', '>=', $requiredQuantity))
            ->when($requiredTotalCost > 0, fn ($q) => $q->where('total_cost', '>=', $requiredTotalCost))
            ->orderByRaw('CASE WHEN supplier_name = ? THEN 0 ELSE 1 END', [$history->supplier_name])
            ->orderByRaw('CASE WHEN purchase_price = ? THEN 0 ELSE 1 END', [$history->purchase_price])
            ->orderByRaw('CASE WHEN user_id = ? THEN 0 ELSE 1 END', [$history->user_id])
            ->orderByDesc('updated_at')
            ->orderBy('id')
            ->first();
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
