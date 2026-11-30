<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ProductAssignment;
use App\Models\Purchase;
use App\Models\SalePrice;
use App\Models\User;
use App\Traits\BusinessScoped;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AssignmentController extends Controller
{
    use BusinessScoped;

    public function index(Request $request): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can access all assignments.'], 403);
        }

        $query = $this->scopeToCurrentBusiness(ProductAssignment::class)
            ->with(['user', 'purchase.product', 'collectionHistories', 'salePrices']);

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->input('user_id'));
        }

        if ($request->filled('status')) {
            $status = $request->input('status');
            if ($status === 'active') {
                $query->whereIn('status', ['assigned', 'in_progress']);
            } elseif ($status === 'overdue') {
                $query->where('due_date', '<', now())->whereIn('status', ['assigned', 'in_progress']);
            } else {
                $query->where('status', $status);
            }
        }

        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->input('start_date'));
        }
        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->input('end_date'));
        }

        $assignments = $query->orderByDesc('created_at')->get();

        $summary = [
            'total_assignments' => $assignments->count(),
            'active_assignments' => $assignments->whereIn('status', ['assigned', 'in_progress'])->count(),
            'completed_assignments' => $assignments->where('status', 'completed')->count(),
            'overdue_assignments' => $assignments->filter(fn ($a) => $a->isOverdue())->count(),
            'total_assigned_qty' => (float) $assignments->sum('assigned_quantity'),
            'total_sold_qty' => (float) $assignments->sum('sold_quantity'),
            'total_collected_qty' => (float) $assignments->sum('total_collected_quantity'),
            'total_remaining_qty' => (float) $assignments->sum('remaining_quantity'),
            'total_cost' => (float) $assignments->sum(fn ($a) => (float) ($a->purchase?->purchase_price ?? 0) * (float) $a->assigned_quantity),
            'total_expected_revenue' => (float) $assignments->sum(fn ($a) => (float) $a->expected_selling_price * (float) $a->assigned_quantity),
            'total_actual_sales' => (float) $assignments->sum('actual_total_sales'),
            'total_actual_profit' => (float) $assignments->sum('actual_profit'),
        ];

        $staff = $this->scopeToCurrentBusiness(User::class)
            ->where('role', 'salesperson')
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'status']);

        return response()->json([
            'summary' => $summary,
            'staff' => $staff,
            'assignments' => $assignments->map(fn ($a) => $this->formatAssignment($a))->values(),
        ]);
    }

    public function formData(): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can assign products.'], 403);
        }

        $staff = $this->scopeToCurrentBusiness(User::class)
            ->where('role', 'salesperson')
            ->where('status', 'active')
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        $batches = $this->scopeToCurrentBusiness(Purchase::class)
            ->with('product')
            ->where('quantity', '>', 0)
            ->orderBy('id')
            ->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'product_id' => $p->product_id,
                'product_name' => $p->product?->name ?? 'N/A',
                'supplier_name' => $p->supplier_name,
                'quantity' => (float) $p->quantity,
                'purchase_price' => (float) $p->purchase_price,
                'seller_profit' => (float) ($p->seller_profit ?? 0),
            ])->values();

        return response()->json([
            'staff' => $staff,
            'batches' => $batches,
            'customer_types' => ['Dealer', 'Wholesaler 1', 'Wholesaler 2', 'Wholesaler 3', 'Consumer'],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can assign products.'], 403);
        }

        $businessId = $this->getBusinessId();
        $validated = $request->validate([
            'user_id' => [
                'required',
                Rule::exists('users', 'id')->where(fn ($q) => $q->where('business_id', $businessId)->where('role', 'salesperson')),
            ],
            'purchase_id' => [
                'required',
                Rule::exists('purchases', 'id')->where(fn ($q) => $q->where('business_id', $businessId)),
            ],
            'assigned_quantity' => ['required', 'numeric', 'min:1'],
            'expected_selling_price' => ['required', 'numeric', 'min:10'],
            'commission_rate' => ['nullable', 'numeric', 'min:0'],
            'due_date' => ['nullable', 'date', 'after:today'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'sale_prices' => ['nullable', 'array'],
            'sale_prices.*.customer_type' => ['required', 'string', 'in:Dealer,Wholesaler 1,Wholesaler 2,Wholesaler 3,Consumer'],
            'sale_prices.*.sale_price' => ['required', 'numeric', 'min:0.01'],
        ]);

        $assignment = DB::transaction(function () use ($validated) {
            $purchase = $this->scopeToCurrentBusiness(Purchase::class)
                ->whereKey($validated['purchase_id'])
                ->lockForUpdate()
                ->firstOrFail();

            if ((float) $validated['assigned_quantity'] > (float) $purchase->quantity) {
                throw ValidationException::withMessages([
                    'assigned_quantity' => 'Not enough quantity available. Available: ' . $purchase->quantity,
                ]);
            }

            $assignment = ProductAssignment::create($this->addBusinessId([
                'user_id' => $validated['user_id'],
                'purchase_id' => $validated['purchase_id'],
                'assigned_quantity' => $validated['assigned_quantity'],
                'expected_selling_price' => $validated['expected_selling_price'],
                'commission_rate' => $validated['commission_rate'] ?? null,
                'commission_amount' => $validated['commission_rate'] ?? null,
                'assigned_date' => now(),
                'due_date' => $validated['due_date'] ?? null,
                'status' => 'assigned',
                'notes' => $validated['notes'] ?? null,
            ]));

            if (! empty($validated['sale_prices'])) {
                $rows = [];
                foreach ($validated['sale_prices'] as $priceRow) {
                    $rows[] = [
                        'product_assignment_id' => $assignment->id,
                        'customer_type' => $priceRow['customer_type'],
                        'sale_price' => $priceRow['sale_price'],
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }
                SalePrice::insert($rows);
            }

            $purchase->decrement('quantity', $validated['assigned_quantity']);
            if ($purchase->product) {
                $purchase->product->decrement('current_stock', $validated['assigned_quantity']);
            }

            return $assignment;
        });

        $assignment->load(['user', 'purchase.product', 'collectionHistories', 'salePrices']);

        return response()->json([
            'message' => 'Product assigned successfully.',
            'assignment' => $this->formatAssignment($assignment),
        ], 201);
    }

    public function show(ProductAssignment $assignment): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can inspect all assignments.'], 403);
        }

        $this->ensureBusinessOwnership($assignment);
        $assignment->load(['user', 'purchase.product', 'sales', 'collectionHistories.collectedBy', 'salePrices']);

        return response()->json([
            'assignment' => $this->formatAssignment($assignment, includeHistory: true),
        ]);
    }

    public function collectReturn(Request $request, ProductAssignment $assignment): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can collect assignment returns.'], 403);
        }

        $this->ensureBusinessOwnership($assignment);

        $validated = $request->validate([
            'returned_quantity' => ['required', 'numeric', 'min:0.01'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $collectedQuantity = (float) $validated['returned_quantity'];
        $newRemainingQuantity = 0.0;

        $lockedAssignment = DB::transaction(function () use ($assignment, $validated, $collectedQuantity, &$newRemainingQuantity) {
            $lockedAssignment = $this->scopeToCurrentBusiness(ProductAssignment::class)
                ->whereKey($assignment->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedPurchase = $this->scopeToCurrentBusiness(Purchase::class)
                ->whereKey($lockedAssignment->purchase_id)
                ->lockForUpdate()
                ->firstOrFail();

            $totalCollected = (float) $lockedAssignment->collectionHistories()->sum('collected_quantity');
            $remainingQuantity = max(
                0,
                (float) $lockedAssignment->assigned_quantity - (float) $lockedAssignment->sold_quantity - $totalCollected
            );

            if ($collectedQuantity > $remainingQuantity) {
                throw ValidationException::withMessages([
                    'returned_quantity' => "Cannot collect more than remaining quantity ({$remainingQuantity}).",
                ]);
            }

            $newRemainingQuantity = $remainingQuantity - $collectedQuantity;

            $lockedAssignment->collectionHistories()->create([
                'collected_by' => auth()->id(),
                'collected_quantity' => $collectedQuantity,
                'remaining_quantity_before' => $remainingQuantity,
                'remaining_quantity_after' => $newRemainingQuantity,
                'notes' => $validated['notes'] ?? null,
                'collected_at' => now(),
            ]);

            $lockedPurchase->increment('quantity', $collectedQuantity);

            if ($newRemainingQuantity <= 0) {
                $lockedAssignment->update([
                    'status' => 'completed',
                    'returned_date' => now(),
                ]);
            }

            return $lockedAssignment;
        });

        $lockedAssignment->load(['user', 'purchase.product', 'collectionHistories.collectedBy', 'salePrices']);

        return response()->json([
            'message' => $newRemainingQuantity <= 0
                ? 'All remaining products collected! Assignment completed.'
                : "Collected {$collectedQuantity} units. {$newRemainingQuantity} units remaining.",
            'assignment' => $this->formatAssignment($lockedAssignment, includeHistory: true),
        ]);
    }

    private function formatAssignment(ProductAssignment $a, bool $includeHistory = false): array
    {
        $data = [
            'id' => $a->id,
            'user_id' => $a->user_id,
            'staff_name' => $a->user?->name ?? 'N/A',
            'staff_email' => $a->user?->email ?? '',
            'purchase_id' => $a->purchase_id,
            'product_name' => $a->purchase?->product?->name ?? 'N/A',
            'purchase_price' => (float) ($a->purchase?->purchase_price ?? 0),
            'assigned_quantity' => (float) $a->assigned_quantity,
            'sold_quantity' => (float) $a->sold_quantity,
            'collected_quantity' => (float) $a->total_collected_quantity,
            'remaining_quantity' => (float) $a->remaining_quantity,
            'expected_selling_price' => (float) $a->expected_selling_price,
            'commission_rate' => (float) ($a->commission_rate ?? 0),
            'actual_total_sales' => (float) ($a->actual_total_sales ?? 0),
            'status' => $a->status,
            'is_overdue' => $a->isOverdue(),
            'assigned_date' => optional($a->assigned_date)->format('Y-m-d'),
            'due_date' => optional($a->due_date)->format('Y-m-d'),
            'notes' => $a->notes,
            'sale_prices' => $a->salePrices->map(fn ($sp) => [
                'customer_type' => $sp->customer_type,
                'sale_price' => (float) $sp->sale_price,
            ])->values(),
        ];

        if ($includeHistory) {
            $data['collection_histories'] = $a->collectionHistories->map(fn ($ch) => [
                'id' => $ch->id,
                'collected_quantity' => (float) $ch->collected_quantity,
                'remaining_before' => (float) $ch->remaining_quantity_before,
                'remaining_after' => (float) $ch->remaining_quantity_after,
                'collected_by' => $ch->collectedBy?->name ?? 'Admin',
                'notes' => $ch->notes,
                'collected_at' => optional($ch->collected_at)->format('Y-m-d H:i'),
            ])->values();
        }

        return $data;
    }
}
