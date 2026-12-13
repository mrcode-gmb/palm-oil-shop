<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Creditor;
use App\Models\CreditorTransaction;
use App\Models\Wallet;
use App\Traits\BusinessScoped;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreditorController extends Controller
{
    use BusinessScoped;

    public function index(Request $request): JsonResponse
    {
        $user = auth()->user();
        $creditorsQuery = $this->scopeToCurrentBusiness(Creditor::class);

        if ($user->isSalesperson()) {
            $creditorsQuery->where('user_id', $user->id);
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $creditorsQuery->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $creditorIdsSubquery = (clone $creditorsQuery)->select('id');

        $summary = [
            'total_creditors' => (clone $creditorsQuery)->count(),
            'total_balance' => (float) (clone $creditorsQuery)->sum('balance'),
            'total_credit' => (float) CreditorTransaction::whereIn('creditor_id', $creditorIdsSubquery)
                ->where('type', 'debit')
                ->sum('amount'),
            'total_paid' => (float) CreditorTransaction::whereIn('creditor_id', (clone $creditorsQuery)->select('id'))
                ->where('type', 'credit')
                ->sum('amount'),
        ];

        $creditors = $creditorsQuery->latest()->get()->map(fn ($c) => [
            'id' => $c->id,
            'name' => $c->name,
            'email' => $c->email,
            'phone' => $c->phone,
            'address' => $c->address,
            'balance' => (float) $c->balance,
            'created_at' => optional($c->created_at)->format('Y-m-d'),
        ])->values();

        return response()->json([
            'summary' => $summary,
            'creditors' => $creditors,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:20'],
            'address' => ['nullable', 'string'],
            'client_request_key' => ['nullable', 'string', 'max:64'],
        ]);

        $businessId = $this->getBusinessId();
        $clientRequestKey = isset($validated['client_request_key'])
            ? trim((string) $validated['client_request_key'])
            : null;
        if ($clientRequestKey === '') {
            $clientRequestKey = null;
        }

        if ($clientRequestKey !== null) {
            $existing = Creditor::where('business_id', $businessId)
                ->where('client_request_key', $clientRequestKey)
                ->first();
            if ($existing) {
                return response()->json([
                    'message' => 'Customer already synced.',
                    'already_synced' => true,
                    'creditor' => [
                        'id' => $existing->id,
                        'name' => $existing->name,
                        'email' => $existing->email,
                        'phone' => $existing->phone,
                        'address' => $existing->address,
                        'balance' => (float) $existing->balance,
                    ],
                ], 200);
            }
        }

        $creditor = Creditor::create($this->addBusinessId([
            'user_id' => auth()->id(),
            'name' => $validated['name'],
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'address' => $validated['address'] ?? null,
            'balance' => 0,
            'client_request_key' => $clientRequestKey,
        ]));

        return response()->json([
            'message' => 'Creditor created successfully.',
            'already_synced' => false,
            'creditor' => [
                'id' => $creditor->id,
                'name' => $creditor->name,
                'email' => $creditor->email,
                'phone' => $creditor->phone,
                'address' => $creditor->address,
                'balance' => (float) $creditor->balance,
            ],
        ], 201);
    }

    public function show(Creditor $creditor): JsonResponse
    {
        $this->ensureBusinessOwnership($creditor);
        if (auth()->user()->isSalesperson() && $creditor->user_id !== auth()->id()) {
            return response()->json(['message' => 'Unauthorized access to this creditor.'], 403);
        }

        $transactions = $creditor->transactions()->latest()->get()->map(fn ($t) => [
            'id' => $t->id,
            'type' => $t->type,
            'amount' => (float) $t->amount,
            'description' => $t->description,
            'running_balance' => (float) $t->running_balance,
            'created_at' => optional($t->created_at)->format('Y-m-d H:i'),
        ])->values();

        $sales = $creditor->sales()->with(['purchase.product', 'user'])->latest()->get()->map(fn ($s) => [
            'id' => $s->id,
            'unique_id' => $s->unique_id,
            'product_name' => $s->purchase?->product?->name ?? 'N/A',
            'quantity' => (float) $s->quantity,
            'total_amount' => (float) $s->total_amount,
            'amount_paid' => (float) ($s->amount_paid ?? 0),
            'sale_date' => optional($s->sale_date)->format('Y-m-d'),
        ])->values();

        $totalCredit = (float) $creditor->transactions()->where('type', 'debit')->sum('amount');
        $totalPaid = (float) $creditor->transactions()->where('type', 'credit')->sum('amount');

        return response()->json([
            'creditor' => [
                'id' => $creditor->id,
                'name' => $creditor->name,
                'email' => $creditor->email,
                'phone' => $creditor->phone,
                'address' => $creditor->address,
                'balance' => (float) $creditor->balance,
                'total_credit' => $totalCredit,
                'total_paid' => $totalPaid,
            ],
            'transactions' => $transactions,
            'sales' => $sales,
        ]);
    }

    public function recordPayment(Request $request, Creditor $creditor): JsonResponse
    {
        $this->ensureBusinessOwnership($creditor);
        if (auth()->user()->isSalesperson() && $creditor->user_id !== auth()->id()) {
            return response()->json(['message' => 'Unauthorized access to this creditor.'], 403);
        }

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'description' => ['nullable', 'string', 'max:255'],
            'client_request_key' => ['nullable', 'string', 'max:64'],
        ]);

        $clientRequestKey = isset($validated['client_request_key'])
            ? trim((string) $validated['client_request_key'])
            : null;
        if ($clientRequestKey === '') {
            $clientRequestKey = null;
        }

        $businessId = $this->getBusinessId();
        $alreadySynced = false;

        DB::transaction(function () use ($creditor, $validated, $businessId, $clientRequestKey, &$alreadySynced) {
            $lockedCreditor = Creditor::whereKey($creditor->id)->lockForUpdate()->firstOrFail();

            if ($clientRequestKey !== null) {
                $existingTx = $lockedCreditor->transactions()
                    ->where('client_request_key', $clientRequestKey)
                    ->first();
                if ($existingTx) {
                    $alreadySynced = true;
                    return;
                }
            }

            if ((float) $lockedCreditor->balance < (float) $validated['amount']) {
                throw ValidationException::withMessages([
                    'amount' => 'Payment amount cannot exceed current balance (' . $lockedCreditor->balance . ').',
                ]);
            }

            $lockedCreditor->balance -= (float) $validated['amount'];
            $lockedCreditor->save();

            $wallet = Wallet::where('business_id', $businessId)->lockForUpdate()->first();
            if (! $wallet) {
                $wallet = Wallet::create([
                    'business_id' => $businessId,
                    'balance' => 0,
                    'currency' => 'NGN',
                    'status' => 'active',
                ]);
            }

            $wallet->credit(
                (float) $validated['amount'],
                $validated['description'] ?: 'Creditor payment',
                ['creditor_id' => $lockedCreditor->id]
            );

            $lockedCreditor->transactions()->create([
                'type' => 'credit',
                'amount' => $validated['amount'],
                'description' => $validated['description'] ?: 'Payment received',
                'running_balance' => $lockedCreditor->balance,
                'client_request_key' => $clientRequestKey,
            ]);
        });

        $creditor->refresh();

        return response()->json([
            'message' => $alreadySynced ? 'Payment already synced.' : 'Payment recorded successfully.',
            'already_synced' => $alreadySynced,
            'balance' => (float) $creditor->balance,
        ]);
    }
}
