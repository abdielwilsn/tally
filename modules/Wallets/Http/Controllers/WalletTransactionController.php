<?php

namespace Modules\Wallets\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Wallets\Http\Requests\ListWalletTransactionsRequest;
use Modules\Wallets\Http\Resources\TransactionHistoryEntryResource;
use Modules\Wallets\Models\Wallet;
use Modules\Wallets\Queries\WalletTransactionHistory;

class WalletTransactionController extends Controller
{
    /**
     * List a wallet's transaction history.
     *
     * Newest first, in the exact order the wallet's balance changed. Each item is one
     * side of a transaction on this wallet: `type` is `debit` for money out and `credit`
     * for money in. Pages are cursor-based: pass `meta.nextCursor` as `cursor` to get the
     * next page, keeping the same filters. `nextCursor` is null on the last page.
     */
    public function index(ListWalletTransactionsRequest $request, Wallet $wallet, WalletTransactionHistory $walletTransactionHistory): AnonymousResourceCollection
    {
        $historyPage = $walletTransactionHistory->fetchPage($wallet->load('ledgerAccount'), $request->filters());

        return TransactionHistoryEntryResource::collection($historyPage->entries)->additional([
            'meta' => [
                'nextCursor' => $historyPage->nextCursor,
                'limit' => $historyPage->limit,
            ],
        ]);
    }
}
