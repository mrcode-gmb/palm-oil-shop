<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdjustmentProduct;
use App\Models\Product;
use App\Models\ProductAssignment;
use App\Models\Purchase;
use App\Traits\BusinessScoped;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InventoryController extends Controller
{
    use BusinessScoped;

    public function index(Request $request): JsonResponse
    {
        $user = auth()->user();

        if ($user->isAdmin()) {
            $query = $this->scopeToCurrentBusiness(Purchase::class)->with('product');

            if ($request->filled('stock_filter')) {
                switch ($request->input('stock_filter')) {
                    case 'low':
                        $query->where('quantity', '<', 10)->where('quantity', '>', 0);
                        break;
                    case 'out':
                        $query->where('quantity', '=', 0);
                        break;
                    case 'available':
                        $query->where('quantity', '>', 0);
                        break;
                }
            } else {
                $query->where('quantity', '>', 0);
            }

            if ($request->filled('unit_type')) {
                $unitType = $request->input('unit_type');
                $query->whereHas('product', fn ($q) => $q->where('unit_type', $unitType));
            }

            if ($request->filled('search')) {
                $search = trim((string) $request->input('search'));
                $query->where(function ($q) use ($search) {
                    $q->where('supplier_name', 'like', "%{$search}%")
                        ->orWhereHas('product', fn ($pq) => $pq->where('name', 'like', "%{$search}%"));
                });
            }

            $batches = $query->orderBy('id')->get()->map(fn ($p) => [
                'id' => $p->id,
                'product_id' => $p->product_id,
                'product_name' => $p->product?->name ?? 'N/A',
                'unit_type' => $p->product?->unit_type ?? '',
                'supplier_name' => $p->supplier_name,
                'quantity' => (float) $p->quantity,
                'purchase_price' => (float) $p->purchase_price,
                'total_cost' => (float) $p->total_cost,
                'purchase_date' => optional($p->purchase_date)->format('Y-m-d'),
                'low_stock_threshold' => (float) ($p->product?->low_stock ?? 10),
                'is_low_stock' => (float) $p->quantity > 0 && (float) $p->quantity < 10,
            ])->values();

            $catalog = $this->scopeToCurrentBusiness(Product::class)
                ->orderBy('name')
                ->get()
                ->map(fn ($product) => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'unit_type' => $product->unit_type,
                    'current_stock' => (float) $product->current_stock,
                    'low_stock' => (float) $product->low_stock,
                    'description' => $product->description,
                ])->values();

            return response()->json([
                'role' => 'admin',
                'batches' => $batches,
                'products' => $catalog,
            ]);
        }

        // Salesperson views assigned inventory
        $query = $this->scopeToCurrentBusiness(ProductAssignment::class)
            ->with(['purchase.product', 'salePrices', 'collectionHistories'])
            ->where('user_id', $user->id);

        if ($request->filled('status_filter') && $request->input('status_filter') !== 'all') {
            $query->where('status', $request->input('status_filter'));
        } else {
            $query->whereIn('status', ['assigned', 'in_progress']);
        }

        $assignments = $query->orderByDesc('created_at')->get()->map(fn ($a) => [
            'id' => $a->id,
            'purchase_id' => $a->purchase_id,
            'product_name' => $a->purchase?->product?->name ?? 'N/A',
            'unit_type' => $a->purchase?->product?->unit_type ?? '',
            'assigned_quantity' => (float) $a->assigned_quantity,
            'sold_quantity' => (float) $a->sold_quantity,
            'collected_quantity' => (float) $a->total_collected_quantity,
            'remaining_quantity' => (float) $a->remaining_quantity,
            'expected_selling_price' => (float) $a->expected_selling_price,
            'commission_rate' => (float) ($a->commission_rate ?? 0),
            'status' => $a->status,
            'assigned_date' => optional($a->assigned_date)->format('Y-m-d'),
            'due_date' => optional($a->due_date)->format('Y-m-d'),
            'sale_prices' => $a->salePrices->map(fn ($sp) => [
                'customer_type' => $sp->customer_type,
                'sale_price' => (float) $sp->sale_price,
            ])->values(),
        ])->values();

        return response()->json([
            'role' => 'salesperson',
            'assignments' => $assignments,
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $user = auth()->user();

        if (! $user->isAdmin()) {
            $assignment = $this->scopeToCurrentBusiness(ProductAssignment::class)
                ->with(['purchase.product', 'salePrices', 'collectionHistories'])
                ->where('user_id', $user->id)
                ->findOrFail($id);

            return response()->json([
                'role' => 'salesperson',
                'assignment' => [
                    'id' => $assignment->id,
                    'purchase_id' => $assignment->purchase_id,
                    'product_name' => $assignment->purchase?->product?->name ?? 'N/A',
                    'unit_type' => $assignment->purchase?->product?->unit_type ?? '',
                    'assigned_quantity' => (float) $assignment->assigned_quantity,
                    'sold_quantity' => (float) $assignment->sold_quantity,
                    'collected_quantity' => (float) $assignment->total_collected_quantity,
                    'remaining_quantity' => (float) $assignment->remaining_quantity,
                    'expected_selling_price' => (float) $assignment->expected_selling_price,
                    'commission_rate' => (float) ($assignment->commission_rate ?? 0),
                    'status' => $assignment->status,
                    'notes' => $assignment->notes,
                    'sale_prices' => $assignment->salePrices->map(fn ($sp) => [
                        'customer_type' => $sp->customer_type,
                        'sale_price' => (float) $sp->sale_price,
                    ])->values(),
                ],
            ]);
        }

        $purchase = $this->scopeToCurrentBusiness(Purchase::class)
            ->with(['product', 'sales.user', 'user'])
            ->findOrFail($id);

        $movements = collect();
        $movements->push([
            'type' => 'purchase',
            'date' => optional($purchase->purchase_date)->format('Y-m-d'),
            'quantity' => (float) $purchase->quantity,
            'description' => "Purchase from {$purchase->supplier_name}",
            'user' => $purchase->user?->name,
            'created_at' => optional($purchase->created_at)->toIso8601String(),
        ]);

        foreach ($purchase->sales as $sale) {
            $movements->push([
                'type' => 'sale',
                'date' => optional($sale->sale_date)->format('Y-m-d'),
                'quantity' => -(float) $sale->quantity,
                'description' => 'Sale to ' . ($sale->customer_name ?: 'Customer'),
                'user' => $sale->user?->name,
                'created_at' => optional($sale->created_at)->toIso8601String(),
            ]);
        }

        $adjustments = AdjustmentProduct::where('purchase_id', $purchase->id)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($adj) => [
                'id' => $adj->id,
                'adjustment' => (float) $adj->adjustment,
                'reason' => $adj->reason,
                'created_at' => optional($adj->created_at)->format('Y-m-d H:i'),
            ])->values();

        return response()->json([
            'role' => 'admin',
            'batch' => [
                'id' => $purchase->id,
                'product_id' => $purchase->product_id,
                'product_name' => $purchase->product?->name ?? 'N/A',
                'unit_type' => $purchase->product?->unit_type ?? '',
                'supplier_name' => $purchase->supplier_name,
                'quantity' => (float) $purchase->quantity,
                'purchase_price' => (float) $purchase->purchase_price,
                'total_cost' => (float) $purchase->total_cost,
                'purchase_date' => optional($purchase->purchase_date)->format('Y-m-d'),
            ],
            'movements' => $movements->sortByDesc('created_at')->values(),
            'adjustments' => $adjustments,
        ]);
    }

    public function storeProduct(Request $request): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can create products.'], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'unit_type' => ['required', 'in:Customize,Uncustomize'],
            'low_stock' => ['required', 'numeric', 'min:0'],
            'description' => ['nullable', 'string'],
        ]);

        $product = Product::create($this->addBusinessId([
            'name' => $validated['name'],
            'unit_type' => $validated['unit_type'],
            'current_stock' => 0,
            'low_stock' => $validated['low_stock'],
            'description' => $validated['description'] ?? null,
        ]));

        return response()->json([
            'message' => 'Product created successfully.',
            'product' => $product,
        ], 201);
    }

    public function updateProduct(Request $request, Product $product): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can update products.'], 403);
        }

        $this->ensureBusinessOwnership($product);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'unit_type' => ['required', 'in:Customize,Uncustomize'],
            'low_stock' => ['nullable', 'numeric', 'min:0'],
            'description' => ['nullable', 'string'],
        ]);

        $product->update([
            'name' => $validated['name'],
            'unit_type' => $validated['unit_type'],
            'low_stock' => $validated['low_stock'] ?? $product->low_stock,
            'description' => $validated['description'] ?? null,
        ]);

        return response()->json([
            'message' => 'Product updated successfully.',
            'product' => $product->fresh(),
        ]);
    }

    public function deleteProduct(Product $product): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can delete products.'], 403);
        }

        $this->ensureBusinessOwnership($product);

        if ($product->purchase()->count() > 0) {
            return response()->json([
                'message' => 'Cannot delete product with existing purchases or sales.',
            ], 422);
        }

        $product->delete();

        return response()->json(['message' => 'Product deleted successfully.']);
    }

    public function adjustStock(Request $request, Purchase $purchase): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can adjust stock.'], 403);
        }

        $this->ensureBusinessOwnership($purchase);

        $validated = $request->validate([
            'adjustment' => ['required', 'numeric'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $newStock = (float) $purchase->quantity + (float) $validated['adjustment'];
        if ($newStock < 0) {
            return response()->json([
                'message' => 'Stock adjustment would result in negative stock.',
                'errors' => ['adjustment' => ['Stock adjustment would result in negative stock.']],
            ], 422);
        }

        $adjustment = DB::transaction(function () use ($purchase, $validated, $newStock) {
            $locked = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            $adj = AdjustmentProduct::create([
                'purchase_id' => $locked->id,
                'adjustment' => $validated['adjustment'],
                'reason' => $validated['reason'],
            ]);
            $locked->update(['quantity' => $newStock]);

            return $adj;
        });

        return response()->json([
            'message' => 'Stock adjusted successfully.',
            'quantity' => $newStock,
            'adjustment' => $adjustment,
        ]);
    }

    public function deleteAdjustment(AdjustmentProduct $adjustment): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can delete stock adjustments.'], 403);
        }

        $purchase = $this->scopeToCurrentBusiness(Purchase::class)
            ->findOrFail($adjustment->purchase_id);

        if ((float) $purchase->quantity < (float) $adjustment->adjustment) {
            return response()->json([
                'message' => 'Cannot revert adjustment because remaining stock is lower than adjustment.',
            ], 422);
        }

        DB::transaction(function () use ($purchase, $adjustment) {
            $locked = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            $locked->update([
                'quantity' => (float) $locked->quantity - (float) $adjustment->adjustment,
            ]);
            $adjustment->delete();
        });

        return response()->json(['message' => 'Adjustment deleted successfully.']);
    }
}
