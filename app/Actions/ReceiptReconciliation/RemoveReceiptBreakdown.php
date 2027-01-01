<?php

namespace App\Actions\ReceiptReconciliation;

use App\Actions\Ledger\RefreshRefundReviews;
use App\Models\ReceiptBreakdown;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class RemoveReceiptBreakdown
{
    public function __construct(private RefreshRefundReviews $refundReviews) {}

    public function handle(User $owner, Transaction $transaction): void
    {
        DB::transaction(function () use ($owner, $transaction): void {
            $currentTransaction = Transaction::query()
                ->whereBelongsTo($owner, 'owner')
                ->whereKey($transaction->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            ReceiptBreakdown::query()
                ->whereBelongsTo($currentTransaction)
                ->lockForUpdate()
                ->firstOrFail()
                ->delete();
            $this->refundReviews->handle($owner, $currentTransaction);
        }, 3);
    }
}
