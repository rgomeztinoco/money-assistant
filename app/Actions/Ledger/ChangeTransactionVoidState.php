<?php

namespace App\Actions\Ledger;

use App\Models\Debt;
use App\Models\Transaction;
use App\Models\User;
use App\TransactionVoidOperation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ChangeTransactionVoidState
{
    public function __construct(private RefreshRefundReviews $refundReviews) {}

    public function handle(
        User $owner,
        Transaction $transaction,
        TransactionVoidOperation $operation,
    ): Transaction {
        return DB::transaction(function () use ($owner, $transaction, $operation): Transaction {
            $currentTransaction = Transaction::query()
                ->whereKey($transaction->getKey())
                ->whereBelongsTo($owner, 'owner')
                ->lockForUpdate()
                ->firstOrFail();

            $this->ensureOperationChangesState($currentTransaction, $operation);

            $entry = $currentTransaction->debtEntry()->first();
            $debt = $entry === null ? null : Debt::query()
                ->whereBelongsTo($owner, 'owner')->whereKey($entry->debt_id)->lockForUpdate()->firstOrFail();

            $currentTransaction->voided_at = $operation === TransactionVoidOperation::Void
                ? now()->toImmutable()
                : null;
            $currentTransaction->save();
            $debt?->ensureNonNegativeBalance('void_state');
            foreach (Debt::whereBelongsTo($owner, 'owner')->whereHas('entries', fn ($q) => $q->where('card_payment_id', $currentTransaction->id))->lockForUpdate()->get() as $linked) {
                $linked->ensureNonNegativeBalance('void_state');
            }

            $this->refundReviews->handle($owner, $currentTransaction);

            return $currentTransaction->refresh();
        }, 3);
    }

    private function ensureOperationChangesState(
        Transaction $transaction,
        TransactionVoidOperation $operation,
    ): void {
        if (
            $operation === TransactionVoidOperation::Void
            && $transaction->voided_at !== null
        ) {
            throw new InvalidArgumentException('This Transaction is already voided.');
        }

        if (
            $operation === TransactionVoidOperation::Restore
            && $transaction->voided_at === null
        ) {
            throw new InvalidArgumentException('This Transaction is already active.');
        }
    }
}
