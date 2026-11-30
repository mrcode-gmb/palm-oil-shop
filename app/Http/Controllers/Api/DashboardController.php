<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CreditorTransaction;
use App\Models\Expenses;
use App\Models\Product;
use App\Models\ProductAssignment;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\User;
use App\Traits\BusinessScoped;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    use BusinessScoped;

    /**
     * Return role-specific dashboard metrics and feeds for Admin or Salesperson.
     */
    public function index(): JsonResponse
    {
        $user = auth()->user();

        if ($user->isAdmin()) {
            return response()->json($this->adminDashboardData());
        }

        return response()->json($this->salesDashboardData($user));
    }

    private function adminDashboardData(): array
    {
        $today = Carbon::today();
        $thisMonth = Carbon::now()->startOfMonth();
        $thisYear = Carbon::now()->startOfYear();

        $totalProducts = $this->scopeToCurrentBusiness(Product::class)->count();
        $totalStock = (float) $this->scopeToCurrentBusiness(Purchase::class)->sum('quantity');
        $totalCostInventory = (float) $this->scopeToCurrentBusiness(Purchase::class)
            ->get()
            ->sum(fn ($purchase) => (float) $purchase->quantity * (float) $purchase->purchase_price);

        $lowStockPurchases = $this->scopeToCurrentBusiness(Purchase::class)
            ->with('product')
            ->where('quantity', '<', 10)
            ->get();

        $lowStockItems = $lowStockPurchases
            ->filter(fn ($p) => (float) $p->quantity >= 1)
            ->values()
            ->map(fn ($p) => [
                'purchase_id' => $p->id,
                'product_id' => $p->product_id,
                'product_name' => $p->product?->name ?? 'N/A',
                'quantity' => (float) $p->quantity,
                'purchase_price' => (float) $p->purchase_price,
            ]);

        $totalStaffsCount = $this->scopeToCurrentBusiness(User::class)
            ->where('role', 'salesperson')
            ->count();

        $todayCashSales = (float) $this->scopeToCurrentBusiness(Sale::class)
            ->whereDate('sale_date', $today)
            ->where('payment_type', '!=', 'credit')
            ->sum('total_amount');

        $todayCreditSales = (float) $this->scopeToCurrentBusiness(Sale::class)
            ->whereDate('sale_date', $today)
            ->where('payment_type', 'credit')
            ->sum('total_amount');

        $todayCreditorPayments = (float) CreditorTransaction::join('creditors', 'creditor_transactions.creditor_id', '=', 'creditors.id')
            ->where('creditors.business_id', $this->getBusinessId())
            ->whereDate('creditor_transactions.created_at', $today)
            ->sum('creditor_transactions.amount');

        $todaySales = $todayCashSales + $todayCreditorPayments;
        $todaySellerCommission = (float) $this->scopeToCurrentBusiness(Sale::class)
            ->whereDate('sale_date', $today)
            ->sum('seller_profit_per_unit');
        $todayExpenses = (float) $this->scopeToCurrentBusiness(Expenses::class)
            ->whereDate('created_at', $today)
            ->sum('amount');

        $monthlySales = (float) $this->scopeToCurrentBusiness(Sale::class)
            ->where('sale_date', '>=', $thisMonth)
            ->sum('total_amount');
        $yearlySales = (float) $this->scopeToCurrentBusiness(Sale::class)
            ->where('sale_date', '>=', $thisYear)
            ->sum('total_amount');

        $recentSales = $this->scopeToCurrentBusiness(Sale::class)
            ->with(['purchase.product', 'user'])
            ->orderByDesc('created_at')
            ->limit(5)
            ->get()
            ->map(fn ($sale) => [
                'id' => $sale->id,
                'unique_id' => $sale->unique_id,
                'product_name' => $sale->purchase?->product?->name ?? 'N/A',
                'seller_name' => $sale->user?->name ?? 'N/A',
                'sale_date' => optional($sale->sale_date)->format('Y-m-d'),
                'quantity' => (float) $sale->quantity,
                'total_amount' => (float) $sale->total_amount,
                'payment_type' => $sale->payment_type,
            ]);

        $recentPurchases = $this->scopeToCurrentBusiness(Purchase::class)
            ->with(['product', 'user'])
            ->orderByDesc('created_at')
            ->limit(5)
            ->get()
            ->map(fn ($purchase) => [
                'id' => $purchase->id,
                'product_name' => $purchase->product?->name ?? 'N/A',
                'supplier_name' => $purchase->supplier_name,
                'purchase_date' => optional($purchase->purchase_date)->format('Y-m-d'),
                'quantity' => (float) $purchase->quantity,
                'total_cost' => (float) $purchase->total_cost,
            ]);

        $topProducts = $this->scopeToCurrentBusiness(Sale::class)
            ->selectRaw('purchase_id, SUM(quantity) as total_sold, SUM(total_amount) as total_revenue')
            ->with('purchase.product')
            ->groupBy('purchase_id')
            ->orderByDesc('total_sold')
            ->limit(5)
            ->get()
            ->map(fn ($item) => [
                'purchase_id' => $item->purchase_id,
                'product_name' => $item->purchase?->product?->name ?? 'N/A',
                'total_sold' => (float) $item->total_sold,
                'total_revenue' => (float) $item->total_revenue,
            ]);

        return [
            'role' => 'admin',
            'stats' => [
                'today_sales' => $todaySales,
                'today_credit_sales' => $todayCreditSales,
                'today_seller_commission' => $todaySellerCommission,
                'today_expenses' => $todayExpenses,
                'total_products' => $totalProducts,
                'total_stock' => $totalStock,
                'total_cost_inventory' => $totalCostInventory,
                'low_stock_count' => $lowStockPurchases->count(),
                'total_staffs_count' => $totalStaffsCount,
                'monthly_sales' => $monthlySales,
                'yearly_sales' => $yearlySales,
            ],
            'top_products' => $topProducts,
            'recent_sales' => $recentSales,
            'recent_purchases' => $recentPurchases,
            'low_stock_items' => $lowStockItems,
        ];
    }

    private function salesDashboardData(User $user): array
    {
        $today = Carbon::today();
        $thisMonth = Carbon::now()->startOfMonth();

        $todayCashSales = (float) $this->scopeToCurrentBusiness(Sale::class)
            ->where('user_id', $user->id)
            ->whereDate('sale_date', $today)
            ->where('payment_type', '!=', 'credit')
            ->sum('total_amount');

        $todayCreditDownPayments = (float) $this->scopeToCurrentBusiness(Sale::class)
            ->where('user_id', $user->id)
            ->whereDate('sale_date', $today)
            ->where('payment_type', '=', 'credit')
            ->sum('amount_paid');

        $todayCreditorPayments = (float) CreditorTransaction::join('creditors', 'creditor_transactions.creditor_id', '=', 'creditors.id')
            ->where('creditors.business_id', $this->getBusinessId())
            ->where('creditors.user_id', $user->id)
            ->whereDate('creditor_transactions.created_at', $today)
            ->where('creditor_transactions.type', 'credit')
            ->sum('creditor_transactions.amount');

        $todaySales = $todayCashSales + $todayCreditorPayments + $todayCreditDownPayments;

        $monthlyCashSales = (float) $this->scopeToCurrentBusiness(Sale::class)
            ->where('user_id', $user->id)
            ->where('sale_date', '>=', $thisMonth)
            ->where('payment_type', '!=', 'credit')
            ->sum('total_amount');

        $monthlyCreditorPayments = (float) CreditorTransaction::join('creditors', 'creditor_transactions.creditor_id', '=', 'creditors.id')
            ->where('creditors.business_id', $this->getBusinessId())
            ->where('creditors.user_id', $user->id)
            ->whereDate('creditor_transactions.created_at', '>=', $thisMonth)
            ->where('creditor_transactions.type', 'credit')
            ->sum('creditor_transactions.amount');

        $monthlySales = $monthlyCashSales + $monthlyCreditorPayments;

        $totalCreditSales = (float) $this->scopeToCurrentBusiness(Sale::class)
            ->where('user_id', $user->id)
            ->where('payment_type', 'credit')
            ->sum('total_amount');

        $recentSales = $this->scopeToCurrentBusiness(Sale::class)
            ->with(['purchase.product', 'user'])
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(fn ($sale) => [
                'id' => $sale->id,
                'unique_id' => $sale->unique_id,
                'product_name' => $sale->purchase?->product?->name ?? 'N/A',
                'sale_date' => optional($sale->sale_date)->format('Y-m-d'),
                'quantity' => (float) $sale->quantity,
                'total_amount' => (float) $sale->total_amount,
                'profit' => (float) $sale->profit,
                'payment_type' => $sale->payment_type,
            ]);

        $assignmentsCollection = $this->scopeToCurrentBusiness(ProductAssignment::class)
            ->with(['purchase.product', 'collectionHistories'])
            ->where('user_id', $user->id)
            ->whereIn('status', ['assigned', 'in_progress'])
            ->get();

        $assignments = $assignmentsCollection->map(function ($assignment) {
            $assigned = (float) $assignment->assigned_quantity;
            $sold = (float) $assignment->sold_quantity;
            $remaining = (float) $assignment->remaining_quantity;
            $soldPercentage = $assigned > 0 ? ($sold / $assigned) * 100 : 0;

            return [
                'id' => $assignment->id,
                'product_name' => $assignment->purchase?->product?->name ?? 'N/A',
                'expected_selling_price' => (float) $assignment->expected_selling_price,
                'assigned_quantity' => $assigned,
                'sold_quantity' => $sold,
                'remaining_quantity' => $remaining,
                'sold_percentage' => round($soldPercentage, 1),
                'status' => $assignment->status,
                'due_date' => optional($assignment->due_date)->format('Y-m-d'),
            ];
        })->values();

        $availableProducts = $this->scopeToCurrentBusiness(ProductAssignment::class)
            ->where('user_id', $user->id)
            ->with(['purchase.product', 'collectionHistories'])
            ->where('assigned_quantity', '>', 0)
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(fn ($assignment) => [
                'assignment_id' => $assignment->id,
                'product_name' => $assignment->purchase?->product?->name ?? 'N/A',
                'unit_type' => $assignment->purchase?->product?->unit_type ?? '',
                'purchase_price' => (float) ($assignment->purchase?->purchase_price ?? 0),
                'expected_selling_price' => (float) $assignment->expected_selling_price,
                'remaining_quantity' => (float) $assignment->remaining_quantity,
            ]);

        return [
            'role' => 'salesperson',
            'stats' => [
                'total_assigned_quantity' => (float) $assignmentsCollection->sum('assigned_quantity'),
                'total_sold_quantity' => (float) $assignmentsCollection->sum('sold_quantity'),
                'total_remaining_quantity' => (float) $assignmentsCollection->sum('remaining_quantity'),
                'today_sales' => $todaySales,
                'total_credit_sales' => $totalCreditSales,
                'monthly_sales' => $monthlySales,
                'commission_rate' => (float) $assignmentsCollection->sum('commission_rate'),
            ],
            'assignments' => $assignments,
            'available_products' => $availableProducts,
            'recent_sales' => $recentSales,
        ];
    }
}
