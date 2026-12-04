@php
    $first = $sales->first();
    $groupIds = $sales->pluck('id')->implode(',');
    $totalQty = $sales->sum('quantity');
    $totalRevenue = $sales->sum('total_amount');
    $totalProfit = $sales->sum('profit');
    $totalCommission = $sales->sum('seller_profit_per_unit');
    $netProfit = $totalProfit - $totalCommission;
    $printRoute = auth()->user()->isSuperAdmin()
        ? route('super-admin.sales.print-multiple-receipts', ['sale_ids' => $groupIds])
        : route('sales.print-multiple-receipts', ['sale_ids' => $groupIds]);
@endphp

<x-shop-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                Group Sale Details ({{ $sales->count() }} items)
            </h2>
            <div class="flex space-x-2">
                <a href="{{ $printRoute }}" target="_blank"
                    class="bg-purple-600 hover:bg-purple-700 text-white px-4 py-2 rounded-md text-sm font-medium transition-colors duration-200">
                    Print Group Receipt
                </a>
                <a href="{{ $backRoute }}"
                    class="bg-gray-600 hover:bg-gray-700 text-white px-4 py-2 rounded-md text-sm font-medium transition-colors duration-200">
                    Back to Sales
                </a>
            </div>
        </div>
    </x-slot>

    <div class="space-y-6">
        <!-- Financial Breakdown -->
        <div class="bg-white overflow-hidden shadow-sm rounded-lg">
            <div class="p-6">
                <h3 class="text-lg font-medium text-gray-900 mb-4">Group Financial Summary</h3>
                <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
                    <div class="bg-blue-50 p-4 rounded-lg text-center">
                        <p class="text-sm text-blue-600">Products</p>
                        <p class="text-2xl font-bold text-blue-800">{{ $sales->count() }}</p>
                        <p class="text-xs text-blue-600">{{ number_format($totalQty, 1) }} total units</p>
                    </div>
                    <div class="bg-green-50 p-4 rounded-lg text-center">
                        <p class="text-sm text-green-600">Total Revenue</p>
                        <p class="text-2xl font-bold text-green-800">₦{{ number_format($totalRevenue, 2) }}</p>
                        <p class="text-xs text-green-600">gross amount</p>
                    </div>
                    <div class="bg-yellow-50 p-4 rounded-lg text-center">
                        <p class="text-sm text-yellow-600">Seller Commission</p>
                        <p class="text-2xl font-bold text-yellow-800">₦{{ number_format($totalCommission, 2) }}</p>
                        <p class="text-xs text-yellow-600">total commission</p>
                    </div>
                    <div class="bg-purple-50 p-4 rounded-lg text-center">
                        <p class="text-sm text-purple-600">Net Profit</p>
                        <p class="text-2xl font-bold text-purple-800">₦{{ number_format($netProfit, 2) }}</p>
                        <p class="text-xs text-purple-600">after commission</p>
                    </div>
                </div>
            </div>
        </div>

        <!-- Transaction & Customer Details -->
        <div class="bg-white overflow-hidden shadow-sm rounded-lg">
            <div class="p-6">
                <h3 class="text-lg font-medium text-gray-900 mb-4">Transaction & Customer Details</h3>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4 text-sm">
                    @if ($first->business)
                        <div>
                            <span class="text-gray-500 block">Business</span>
                            <span class="font-medium text-gray-900">{{ $first->business->name }}</span>
                        </div>
                    @endif
                    <div>
                        <span class="text-gray-500 block">Customer</span>
                        <span class="font-medium text-gray-900">{{ $first->customer_name ?: 'Walk-in Customer' }}</span>
                    </div>
                    <div>
                        <span class="text-gray-500 block">Salesperson</span>
                        <span class="font-medium text-gray-900">{{ $first->user->name ?? 'N/A' }}</span>
                    </div>
                    <div>
                        <span class="text-gray-500 block">Payment Method</span>
                        <span class="font-medium text-gray-900 uppercase">{{ str_replace('_', ' ', $first->payment_type ?? 'cash') }}</span>
                    </div>
                    <div>
                        <span class="text-gray-500 block">Amount Paid (Credit)</span>
                        <span class="font-medium text-gray-900">₦{{ number_format($first->amount_paid ?? 0, 2) }}</span>
                    </div>
                    <div>
                        <span class="text-gray-500 block">Date & Time</span>
                        <span class="font-medium text-gray-900">{{ $first->created_at?->format('M d, Y g:i A') }}</span>
                    </div>
                    @if ($first->notes)
                        <div class="md:col-span-3">
                            <span class="text-gray-500 block">Notes</span>
                            <span class="font-medium text-gray-900">{{ $first->notes }}</span>
                        </div>
                    @endif
                </div>
            </div>
        </div>

        <!-- Sold Products Table -->
        <div class="bg-white overflow-hidden shadow-sm rounded-lg">
            <div class="p-6">
                <h3 class="text-lg font-medium text-gray-900 mb-4">Sold Products in This Group</h3>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Sale ID</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Product</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Quantity</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Unit Price</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Total</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Profit</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            @foreach ($sales as $item)
                                <tr class="hover:bg-gray-50">
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600">#{{ $item->unique_id }}</td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900">
                                        {{ $item->purchase->product->name ?? 'N/A' }}
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">{{ number_format($item->quantity, 1) }}</td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">₦{{ number_format($item->selling_price_per_unit, 2) }}</td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-semibold text-green-600">₦{{ number_format($item->total_amount, 2) }}</td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-purple-600">₦{{ number_format($item->profit, 2) }}</td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-medium space-x-2">
                                        @if (auth()->user()->isSuperAdmin())
                                            <a href="{{ route('super-admin.sales.show', $item) }}" class="text-blue-600 hover:text-blue-900">View</a>
                                        @else
                                            <a href="{{ route('sales.show', $item) }}" class="text-blue-600 hover:text-blue-900">View</a>
                                            @if (auth()->user()->isAdmin())
                                                <a href="{{ route('sales.edit', $item) }}" class="text-indigo-600 hover:text-indigo-900">Edit</a>
                                            @endif
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</x-shop-layout>
