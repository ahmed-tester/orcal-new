<?php

namespace App\Http\Controllers;

use App\Models\TreasuryTransaction;
use App\Services\CompanyAccessScopeService;
use Illuminate\Support\Facades\Gate;

class TreasuryVoucherController extends Controller
{
    public function print(TreasuryTransaction $transaction)
    {
        Gate::authorize('view', $transaction);
        abort_unless(
            CompanyAccessScopeService::apply(TreasuryTransaction::query())->whereKey($transaction->getKey())->exists(),
            403
        );

        $transaction->load(['company', 'paymentCollectionItem', 'executor.user']);

        return view('treasury.voucher-print', compact('transaction'));
    }
}
