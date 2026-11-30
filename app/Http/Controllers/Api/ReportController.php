<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Purchase;
use App\Models\Sale;
use App\Traits\BusinessScoped;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    use BusinessScoped;

    public function overview(): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can access reports.'], 403);
        }

        $todaySales = (float) $this->scopeToCurrentBusiness(Sale::class)
            ->whereDate('created_at', today())
            ->sum('total_amount');

        $todayProfit = (float) $this->scopeToCurrentBusiness(Sale::class)
            ->whereDate('created_at', today())
            ->sum('profit');

        $monthlySales = (float) $this->scopeToCurrentBusiness(Sale::class)
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->sum('total_amount');

        $lowStockItems = $this->scopeToCurrentBusiness(Purchase::class)
            ->where('quantity', '<', 10)
            ->count();

        $topProducts = $this->scopeToCurrentBusiness(Sale::class)
            ->with('purchase.product')
            ->selectRaw('purchase_id, SUM(quantity) as total_sold, SUM(total_amount) as total_revenue')
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->groupBy('purchase_id')
            ->orderByDesc('total_sold')
            ->limit(5)
            ->get()
            ->map(fn ($item) => [
                'product_name' => $item->purchase?->product?->name ?? 'N/A',
                'total_sold' => (float) $item->total_sold,
                'total_revenue' => (float) $item->total_revenue,
            ])->values();

        $topSalespeople = $this->scopeToCurrentBusiness(Sale::class)
            ->with('user')
            ->selectRaw('user_id, SUM(total_amount) as total_sales, SUM(profit) as total_profit, COUNT(*) as sales_count')
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->groupBy('user_id')
            ->orderByDesc('total_sales')
            ->limit(5)
            ->get()
            ->map(fn ($item) => [
                'name' => $item->user?->name ?? 'N/A',
                'total_sales' => (float) $item->total_sales,
                'total_profit' => (float) $item->total_profit,
                'sales_count' => (int) $item->sales_count,
            ])->values();

        return response()->json([
            'today_sales' => $todaySales,
            'today_profit' => $todayProfit,
            'monthly_sales' => $monthlySales,
            'low_stock_items' => $lowStockItems,
            'top_products' => $topProducts,
            'top_salespeople' => $topSalespeople,
        ]);
    }

    public function sales(Request $request): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can access reports.'], 403);
        }

        $startDate = $request->input('start_date', Carbon::now()->startOfMonth()->format('Y-m-d'));
        $endDate = $request->input('end_date', Carbon::now()->format('Y-m-d'));

        $query = $this->scopeToCurrentBusiness(Sale::class)
            ->with(['purchase.product', 'user'])
            ->whereDate('sale_date', '>=', $startDate)
            ->whereDate('sale_date', '<=', $endDate);

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->input('user_id'));
        }

        $sales = $query->orderByDesc('sale_date')->get();

        $productBreakdown = $sales->groupBy('purchase_id')->map(function ($group) {
            $first = $group->first();
            return [
                'product_name' => $first->purchase?->product?->name ?? 'N/A',
                'quantity' => (float) $group->sum('quantity'),
                'total_sales' => (float) $group->sum('total_amount'),
                'profit' => (float) $group->sum('profit'),
            ];
        })->values();

        return response()->json([
            'start_date' => $startDate,
            'end_date' => $endDate,
            'total_sales' => (float) $sales->sum('total_amount'),
            'total_profit' => (float) $sales->sum('profit'),
            'total_quantity' => (float) $sales->sum('quantity'),
            'product_breakdown' => $productBreakdown,
        ]);
    }

    public function profit(Request $request): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can access reports.'], 403);
        }

        $period = $request->input('period', 'monthly');
        $year = (int) $request->input('year', Carbon::now()->year);
        $profits = [];

        if ($period === 'monthly') {
            for ($month = 1; $month <= 12; $month++) {
                $startDate = Carbon::create($year, $month, 1)->startOfMonth();
                $endDate = Carbon::create($year, $month, 1)->endOfMonth();

                $monthlyProfit = (float) $this->scopeToCurrentBusiness(Sale::class)
                    ->whereDate('sale_date', '>=', $startDate)
                    ->whereDate('sale_date', '<=', $endDate)
                    ->sum('profit');

                $monthlySales = (float) $this->scopeToCurrentBusiness(Sale::class)
                    ->whereDate('sale_date', '>=', $startDate)
                    ->whereDate('sale_date', '<=', $endDate)
                    ->sum('total_amount');

                $profits[] = [
                    'period' => $startDate->format('F Y'),
                    'sales' => $monthlySales,
                    'profit' => $monthlyProfit,
                    'margin' => $monthlySales > 0 ? round(($monthlyProfit / $monthlySales) * 100, 1) : 0,
                ];
            }
        } else {
            $startDate = Carbon::now()->startOfMonth();
            $endDate = Carbon::now()->endOfMonth();
            for ($date = $startDate->copy(); $date <= $endDate; $date->addDay()) {
                $dailyProfit = (float) $this->scopeToCurrentBusiness(Sale::class)
                    ->whereDate('sale_date', $date)
                    ->sum('profit');

                $dailySales = (float) $this->scopeToCurrentBusiness(Sale::class)
                    ->whereDate('sale_date', $date)
                    ->sum('total_amount');

                if ($dailySales > 0 || $dailyProfit > 0) {
                    $profits[] = [
                        'period' => $date->format('M d, Y'),
                        'sales' => $dailySales,
                        'profit' => $dailyProfit,
                        'margin' => $dailySales > 0 ? round(($dailyProfit / $dailySales) * 100, 1) : 0,
                    ];
                }
            }
        }

        return response()->json([
            'period' => $period,
            'year' => $year,
            'items' => $profits,
        ]);
    }

    public function inventory(): JsonResponse
    {
        if (! auth()->user()->isAdmin()) {
            return response()->json(['message' => 'Only admins can access reports.'], 403);
        }

        $batches = $this->scopeToCurrentBusiness(Purchase::class)
            ->with(['product', 'sales'])
            ->get()
            ->map(function ($purchase) {
                $qty = (float) $purchase->quantity;
                $unitCost = (float) $purchase->purchase_price;
                $stockValue = $qty * $unitCost;

                return [
                    'id' => $purchase->id,
                    'product_name' => $purchase->product?->name ?? 'N/A',
                    'supplier_name' => $purchase->supplier_name,
                    'current_stock' => $qty,
                    'unit_cost' => $unitCost,
                    'total_sold' => (float) $purchase->sales->sum('quantity'),
                    'stock_value' => $stockValue,
                ];
            })->values();

        return response()->json([
            'total_stock_value' => (float) $batches->sum('stock_value'),
            'total_units' => (float) $batches->sum('current_stock'),
            'batches' => $batches,
        ]);
    }
}
