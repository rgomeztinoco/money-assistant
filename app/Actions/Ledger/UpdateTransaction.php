<?php

namespace App\Actions\Ledger;

use App\Actions\Debts\SyncDebtAllocation;
use App\CategoryAssignmentProvenance;
use App\Currency;
use App\DebtEntryKind;
use App\ExactInteger;
use App\IncomeSource;
use App\Models\Debt;
use App\Models\DebtEntry;
use App\Models\Transaction;
use App\Models\User;
use App\MovementDirection;
use App\RefundRelationshipReviewReason;
use App\ReviewableTransactionField;
use App\Rules\TransactionClassificationRules;
use App\StatementMovementClassification;
use App\TransactionKind;
use App\TransferPurpose;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UpdateTransaction
{
    public function __construct(private SyncDebtAllocation $syncDebtAllocation) {}

    public function handle(
        User $owner,
        Transaction $transaction,
        CarbonImmutable $occurredOn,
        int $amountMinor,
        Currency $currency,
        TransactionKind $kind,
        MovementDirection $direction,
        string $description,
        ?IncomeSource $incomeSource,
        ?TransferPurpose $transferPurpose,
        ?string $instrumentLabel,
        ?string $instrumentLastFour,
        ?int $categoryId,
        ?int $originalSpendingId,
        bool $removeReceiptBreakdown,
        ?int $debtId = null,
        ?DebtEntryKind $debtEntryKind = null,
        bool $unlinkDebt = false,
        ?int $debtPrincipalMinor = null,
        ?int $debtInterestMinor = null,
        bool $debtInterestIsNew = false,
    ): Transaction {
        return DB::transaction(function () use ($owner, $transaction, $occurredOn, $amountMinor, $currency, $kind, $direction, $description, $incomeSource, $transferPurpose, $instrumentLabel, $instrumentLastFour, $categoryId, $originalSpendingId, $removeReceiptBreakdown, $debtId, $debtEntryKind, $unlinkDebt, $debtPrincipalMinor, $debtInterestMinor, $debtInterestIsNew): Transaction {
            $currentTransaction = Transaction::query()
                ->whereBelongsTo($owner, 'owner')
                ->whereKey($transaction->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $this->validateClassification($owner, $currentTransaction, $kind, $currency, $originalSpendingId);

            if (! $unlinkDebt && $kind === TransactionKind::Debt && $debtEntryKind === DebtEntryKind::Repayment && $debtId) {
                $linked = Debt::query()->whereBelongsTo($owner, 'owner')->findOrFail($debtId);
                if ($linked->spendsRepayments()) {
                    $kind = TransactionKind::Spending;
                    $categoryId ??= $currentTransaction->category_id ?? $linked->category_id;
                }
            }
            if ($debtId && $this->hasInstallments($currentTransaction)) {
                throw ValidationException::withMessages(['debt_id' => 'A financed purchase or allocated card transfer cannot also be a direct debt payment.']);
            }
            if (($currentTransaction->kind !== $kind || $currentTransaction->currency !== $currency || $currentTransaction->amount_minor !== $amountMinor || $currentTransaction->occurred_on->ne($occurredOn) || $currentTransaction->transfer_purpose !== $transferPurpose || $currentTransaction->direction !== $direction) && $this->hasInstallments($currentTransaction)) {
                throw ValidationException::withMessages(['kind' => 'Unlink the installment plan or undo the card allocation before changing this movement.']);
            }
            $previousKind = $currentTransaction->kind;
            $previousOriginalSpendingId = $currentTransaction->original_spending_id;
            $amountChanged = $currentTransaction->amount_minor !== $amountMinor;
            $normalizedDescription = Str::squish($description);
            $remainingProvisionalFields = $this->remainingProvisionalFields(
                $currentTransaction,
                $occurredOn,
                $amountMinor,
                $currency,
                $kind,
                $normalizedDescription,
            );

            $currentTransaction->forceFill([
                'occurred_on' => $occurredOn,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'kind' => $kind,
                'direction' => $direction,
                'income_source' => $kind === TransactionKind::Income ? $incomeSource : null,
                'transfer_purpose' => $kind === TransactionKind::Transfer ? $transferPurpose : null,
                'description' => $normalizedDescription,
                'instrument_label' => filled($instrumentLabel)
                    ? Str::squish($instrumentLabel)
                    : null,
                'instrument_last_four' => $instrumentLastFour,
                'category_id' => $kind->supportsCategory() || $kind === TransactionKind::Debt ? $categoryId : null,
                'category_assignment_provenance' => (! $kind->supportsCategory() && $kind !== TransactionKind::Debt) || $categoryId === null
                    ? null
                    : CategoryAssignmentProvenance::Owner,
                'merchant_rule_id' => null,
                'original_spending_id' => $kind === TransactionKind::Refund
                    ? $originalSpendingId
                    : null,
                'provisional_fields' => $remainingProvisionalFields,
            ]);
            $currentTransaction->refund_relationship_review_reasons = $this->refundReviewReasons(
                $currentTransaction,
            );
            $currentTransaction->save();
            $this->syncDebtAllocation->handle($owner, $currentTransaction, $debtId, $debtEntryKind, $unlinkDebt, $debtPrincipalMinor, $debtInterestMinor, $debtInterestIsNew);
            $currentTransaction->unsetRelation('debtEntry');
            if ($kind === TransactionKind::Debt && ! $currentTransaction->hasSpendingContribution()) {
                $currentTransaction->category_id = null;
                $currentTransaction->category_assignment_provenance = null;
            }
            $currentTransaction->save();
            if ($kind === TransactionKind::Debt || $previousKind === TransactionKind::Debt) {
                $classification = match ($kind) {
                    TransactionKind::Debt => StatementMovementClassification::Debt,
                    TransactionKind::Spending => StatementMovementClassification::Purchase,
                    TransactionKind::Refund => StatementMovementClassification::Refund,
                    TransactionKind::Income => StatementMovementClassification::Income,
                    TransactionKind::Transfer => match ($transferPurpose) {
                        TransferPurpose::Savings => StatementMovementClassification::Savings,
                        TransferPurpose::CardPayment => StatementMovementClassification::CardPayment,
                        default => StatementMovementClassification::Transfer,
                    },
                };
                $currentTransaction->statementMovement()->update(['classification' => $classification]);
            }

            if ((! $kind->supportsCategory()) || ($removeReceiptBreakdown && $amountChanged)) {
                $currentTransaction->receiptBreakdown()->lockForUpdate()->first()?->delete();
            }

            $this->refreshAffectedRefunds($owner, $currentTransaction, $previousKind, $previousOriginalSpendingId);

            return $currentTransaction->refresh();
        }, 3);
    }

    private function hasInstallments(Transaction $transaction): bool
    {
        return Debt::where('purchase_id', $transaction->id)->exists() || DebtEntry::where('card_payment_id', $transaction->id)->exists();
    }

    public function changeKind(
        User $owner,
        int $transactionId,
        TransactionKind $kind,
        ?IncomeSource $incomeSource,
        ?TransferPurpose $transferPurpose,
        ?int $originalSpendingId,
        bool $originalSpendingSpecified,
    ): Transaction {
        return DB::transaction(function () use ($owner, $transactionId, $kind, $incomeSource, $transferPurpose, $originalSpendingId, $originalSpendingSpecified): Transaction {
            $transaction = Transaction::query()->whereBelongsTo($owner, 'owner')->whereKey($transactionId)->lockForUpdate()->firstOrFail();
            if ($transaction->voided_at !== null) {
                throw ValidationException::withMessages(['transaction' => 'A Voided Transaction cannot change Kind.']);
            }
            if ($transaction->kind === TransactionKind::Debt || $kind === TransactionKind::Debt || $transaction->debtEntry()->exists() || $this->hasInstallments($transaction)) {
                throw ValidationException::withMessages(['kind' => 'Change Debt Transactions in the app so their debt allocation stays consistent.']);
            }
            Validator::validate([
                'kind' => $kind->value, 'income_source' => $incomeSource?->value, 'transfer_purpose' => $transferPurpose?->value,
            ], TransactionClassificationRules::fields($kind->value));
            $this->validateClassification($owner, $transaction, $kind, $transaction->currency, $originalSpendingSpecified ? $originalSpendingId : null);
            $previousKind = $transaction->kind;
            $previousOriginalSpendingId = $transaction->original_spending_id;

            $transaction->kind = $kind;
            $transaction->income_source = $kind === TransactionKind::Income ? $incomeSource : null;
            $transaction->transfer_purpose = $kind === TransactionKind::Transfer ? $transferPurpose : null;
            $transaction->original_spending_id = $kind === TransactionKind::Refund
                ? ($originalSpendingSpecified ? $originalSpendingId : ($previousKind === TransactionKind::Refund ? $previousOriginalSpendingId : null))
                : null;
            if ($previousKind !== $kind) {
                $transaction->provisional_fields = array_values(array_diff($transaction->provisional_fields, [ReviewableTransactionField::Kind->value]));
            }
            if (! $kind->supportsCategory()) {
                $transaction->category_id = null;
                $transaction->category_assignment_provenance = null;
                $transaction->merchant_rule_id = null;
                $transaction->receiptBreakdown()->lockForUpdate()->first()?->delete();
            }
            $transaction->refund_relationship_review_reasons = $this->refundReviewReasons($transaction);
            $transaction->save();
            $this->refreshAffectedRefunds($owner, $transaction, $previousKind, $previousOriginalSpendingId);

            return $transaction->refresh();
        }, 3);
    }

    private function refreshAffectedRefunds(User $owner, Transaction $currentTransaction, TransactionKind $previousKind, ?int $previousOriginalSpendingId): void
    {
        $affectedSpendingIds = array_filter([
            $previousKind === TransactionKind::Spending ? $currentTransaction->id : null,
            $previousOriginalSpendingId,
            $currentTransaction->kind === TransactionKind::Spending ? $currentTransaction->id : null,
            $currentTransaction->original_spending_id,
        ]);

        foreach (array_unique($affectedSpendingIds) as $spendingId) {
            $this->refreshLinkedRefundReviewReasons($owner, $spendingId);
        }
    }

    public function validateClassification(
        User $owner,
        Transaction $transaction,
        TransactionKind $kind,
        Currency $currency,
        ?int $originalSpendingId,
    ): void {
        if ($originalSpendingId !== null) {
            if ($kind !== TransactionKind::Refund) {
                throw ValidationException::withMessages(['original_spending_id' => 'Only a Refund can link to an original spending.']);
            }

            if ($originalSpendingId === $transaction->id) {
                throw ValidationException::withMessages(['original_spending_id' => 'A Transaction cannot link to itself.']);
            }

            $spending = Transaction::query()
                ->whereBelongsTo($owner, 'owner')
                ->whereKey($originalSpendingId)
                ->where('kind', TransactionKind::Spending->value)
                ->whereNull('voided_at')
                ->lockForUpdate()
                ->first();

            if ($spending === null) {
                throw ValidationException::withMessages(['original_spending_id' => 'Choose an active Spending Transaction owned by you.']);
            }
            if ($spending->currency !== $currency) {
                throw ValidationException::withMessages(['original_spending_id' => 'A Refund and its original spending must use the same currency.']);
            }
        }

        $linkedRefunds = $transaction->linkedRefunds()->whereNull('voided_at')->lockForUpdate()->get();
        if (($kind !== TransactionKind::Spending && $linkedRefunds->isNotEmpty())
            || $linkedRefunds->contains(fn (Transaction $refund): bool => $refund->currency !== $currency)) {
            throw ValidationException::withMessages(['kind' => 'This Spending has linked Refunds. Update or unlink those Refunds before changing its Kind or currency.']);
        }
    }

    /** @return list<string> */
    private function refundReviewReasons(Transaction $refund): array
    {
        if (
            $refund->kind !== TransactionKind::Refund
            || $refund->original_spending_id === null
            || $refund->voided_at !== null
        ) {
            return [];
        }

        $spending = Transaction::query()
            ->whereKey($refund->original_spending_id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($spending->kind !== TransactionKind::Spending || $spending->voided_at !== null) {
            return [];
        }
        $linkedRefundTotal = ExactInteger::from((string) Transaction::query()
            ->where('original_spending_id', $spending->getKey())
            ->where('id', '<>', $refund->getKey())
            ->whereNull('voided_at')
            ->sum('amount_minor'))
            ->add(ExactInteger::from($refund->amount_minor));
        $reviewReasons = [];

        if ($linkedRefundTotal->compare(ExactInteger::from($spending->amount_minor)) === 1) {
            $reviewReasons[] = RefundRelationshipReviewReason::CumulativeRefundsExceedSpending->value;
        }

        if ($spending->receiptBreakdown()->exists()) {
            $reviewReasons[] = RefundRelationshipReviewReason::ReceiptBreakdownAllocationRequiresReview->value;
        }

        return $reviewReasons;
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

    /** @return list<string> */
    private function remainingProvisionalFields(
        Transaction $transaction,
        CarbonImmutable $occurredOn,
        int $amountMinor,
        Currency $currency,
        TransactionKind $kind,
        string $description,
    ): array {
        return array_values(array_filter(
            $transaction->provisional_fields,
            function (string $fieldName) use ($transaction, $occurredOn, $amountMinor, $currency, $kind, $description): bool {
                return ! match (ReviewableTransactionField::from($fieldName)) {
                    ReviewableTransactionField::OccurredOn => $transaction->occurred_on->toDateString() !== $occurredOn->toDateString(),
                    ReviewableTransactionField::AmountMinor => $transaction->amount_minor !== $amountMinor,
                    ReviewableTransactionField::Currency => $transaction->currency !== $currency,
                    ReviewableTransactionField::Kind => $transaction->kind !== $kind,
                    ReviewableTransactionField::Description => $transaction->description !== $description,
                };
            },
        ));
    }
}
