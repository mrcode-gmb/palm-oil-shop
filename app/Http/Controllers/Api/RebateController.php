<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Purchase;
use App\Models\Rebate;
use App\Traits\BusinessScoped;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class RebateController extends Controller
{
    use BusinessScoped;

    public function index(Request $request): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can access rebates.'], 403);
        }

        $query = Rebate::query()
            ->with(['purchase.product', 'creator'])
            ->whereHas('purchase', fn ($q) => $this->applyBusinessScope($q));

        if ($request->filled('purchase_id')) {
            $query->where('purchase_id', $request->input('purchase_id'));
        }
        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->input('start_date'));
        }
        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->input('end_date'));
        }

        $rebates = $query->orderByDesc('created_at')->get()->map(fn ($r) => [
            'id' => $r->id,
            'purchase_id' => $r->purchase_id,
            'product_name' => $r->purchase?->product?->name ?? 'N/A',
            'supplier_name' => $r->purchase?->supplier_name ?? '',
            'quantity' => (int) $r->quantity,
            'unit_purchase_price' => (float) $r->unit_purchase_price,
            'total_cost' => (float) $r->total_cost,
            'note' => $r->note,
            'created_by_name' => $r->creator?->name ?? 'N/A',
            'created_at' => optional($r->created_at)->format('Y-m-d H:i'),
        ])->values();

        $purchases = $this->scopeToCurrentBusiness(Purchase::class)
            ->with('product')
            ->orderByDesc('id')
            ->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'product_name' => $p->product?->name ?? 'N/A',
                'supplier_name' => $p->supplier_name,
                'quantity' => (float) $p->quantity,
                'purchase_price' => (float) $p->purchase_price,
            ])->values();

        return response()->json([
            'rebates' => $rebates,
            'purchases' => $purchases,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can create rebates.'], 403);
        }

        $validated = $request->validate([
            'purchase_id' => [
                'required',
                'integer',
                Rule::exists('purchases', 'id')->where(fn ($q) => $q->where('business_id', auth()->user()->business_id)),
            ],
            'quantity' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string'],
        ]);

        $rebate = DB::transaction(function () use ($validated) {
            $purchase = $this->scopeToCurrentBusiness(Purchase::class)
                ->whereKey($validated['purchase_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $quantity = (int) $validated['quantity'];
            $unitPurchasePrice = (float) $purchase->purchase_price;
            $totalCost = round($quantity * $unitPurchasePrice, 2);

            $purchase->update([
                'quantity' => (float) $purchase->quantity + $quantity,
            ]);

            $rebate = Rebate::create([
                'purchase_id' => $purchase->id,
                'quantity' => $quantity,
                'unit_purchase_price' => $unitPurchasePrice,
                'total_cost' => $totalCost,
                'note' => $validated['note'] ?? null,
                'created_by' => auth()->id(),
            ]);

            $this->logRebateInPurchaseHistory(
                $purchase,
                $quantity,
                $unitPurchasePrice,
                $totalCost,
                $validated['note'] ?? null
            );

            return $rebate;
        });

        return response()->json([
            'message' => 'Rebate recorded successfully.',
            'rebate' => $rebate->load(['purchase.product', 'creator']),
        ], 201);
    }

    public function destroy(Rebate $rebate): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can delete rebates.'], 403);
        }

        $purchase = $this->scopeToCurrentBusiness(Purchase::class)
            ->whereKey($rebate->purchase_id)
            ->firstOrFail();

        if ((float) $purchase->quantity < (float) $rebate->quantity) {
            return response()->json([
                'message' => 'Cannot delete this rebate because stock would become negative.',
            ], 422);
        }

        DB::transaction(function () use ($rebate) {
            $locked = $this->scopeToCurrentBusiness(Purchase::class)
                ->whereKey($rebate->purchase_id)
                ->lockForUpdate()
                ->firstOrFail();

            $locked->update([
                'quantity' => (float) $locked->quantity - (float) $rebate->quantity,
            ]);
            $rebate->delete();
        });

        return response()->json(['message' => 'Rebate deleted and stock reverted.']);
    }

    private function logRebateInPurchaseHistory(
        Purchase $purchase,
        int $quantity,
        float $unitPurchasePrice,
        float $totalCost,
        ?string $note = null
    ): void {
        if (! Schema::hasTable('purchase_histories')) {
            return;
        }

        $columns = Schema::getColumnListing('purchase_histories');
        $now = now();
        $payload = [];

        $map = [
            'purchase_id' => $purchase->id,
            'product_id' => $purchase->product_id,
            'user_id' => auth()->id(),
            'business_id' => auth()->user()->business_id,
            'supplier_name' => $purchase->supplier_name ?: 'REBATE',
            'supplier_phone' => $purchase->supplier_phone,
            'quantity' => $quantity,
            'qty_in' => $quantity,
            'purchase_price' => $unitPurchasePrice,
            'total_cost' => $totalCost,
            'selling_price' => $purchase->selling_price,
            'seller_profit' => $purchase->seller_profit,
            'purchase_date' => $now->toDateString(),
            'type' => 'REBATE',
            'notes' => $note ? 'REBATE: ' . $note : 'REBATE',
            'created_at' => $now,
            'updated_at' => $now,
        ];

        foreach ($map as $column => $value) {
            if (in_array($column, $columns, true)) {
                $payload[$column] = $value;
            }
        }

        if (empty($payload)) {
            return;
        }

        try {
            DB::table('purchase_histories')->insert($payload);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
