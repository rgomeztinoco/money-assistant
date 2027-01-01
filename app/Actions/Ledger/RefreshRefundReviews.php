<?php

namespace App\Actions\Ledger;

use App\ExactInteger;
use App\Models\Transaction;
use App\Models\User;
use App\RefundRelationshipReviewReason;
use App\TransactionKind;

final class RefreshRefundReviews
{
    public function handle(User $owner, Transaction $transaction, ?int $previousSpendingId = null): void
    {
        if ($transaction->original_spending_id === null && $transaction->refund_relationship_review_reasons !== []) {
            $transaction->refund_relationship_review_reasons = [];
            $transaction->save();
        }

        $spendingIds = array_filter([
            $previousSpendingId,
            $transaction->original_spending_id,
            $transaction->kind === TransactionKind::Spending ? $transaction->id : null,
        ]);
        foreach (array_unique($spendingIds) as $id) {
            $this->refreshLinkedRefundReviewReasons($owner, $id);
        }
    }

    private function refreshLinkedRefundReviewReasons(User $owner, int $spendingId): void
    {
        $spending = Transaction::query()
            ->whereBelongsTo($owner, 'owner')
            ->whereKey($spendingId)
            ->lockForUpdate()
            ->first();

        if ($spending === null) {
            return;
        }

        $linkedRefunds = Transaction::query()
            ->whereBelongsTo($owner, 'owner')
            ->where('original_spending_id', $spendingId)
            ->lockForUpdate()
            ->get();
        if ($linkedRefunds->isEmpty()) {
            return;
        }

        $activeRefundTotal = ExactInteger::from(0);

        foreach ($linkedRefunds->whereNull('voided_at') as $linkedRefund) {
            $activeRefundTotal = $activeRefundTotal->add(
                ExactInteger::from($linkedRefund->amount_minor),
            );
        }

        $reviewReasons = [];

        if (
            $spending->kind === TransactionKind::Spending
            && $spending->voided_at === null
        ) {
            if ($activeRefundTotal->compare(ExactInteger::from($spending->amount_minor)) === 1) {
                $reviewReasons[] = RefundRelationshipReviewReason::CumulativeRefundsExceedSpending->value;
            }

            if ($spending->receiptBreakdown()->exists()) {
                $reviewReasons[] = RefundRelationshipReviewReason::ReceiptBreakdownAllocationRequiresReview->value;
            }
        }

        foreach ($linkedRefunds as $linkedRefund) {
            $linkedRefund->refund_relationship_review_reasons = $linkedRefund->voided_at === null
                ? $reviewReasons
                : [];

            if ($linkedRefund->isDirty('refund_relationship_review_reasons')) {
                $linkedRefund->save();
            }
        }
    }
}
