<?php

namespace App\Actions\Breakdown;

use App\Actions\Categorization\MatchingMerchantTransactions;
use App\Actions\Categorization\SaveMerchantRule;
use App\CategoryAssignmentProvenance;
use App\IncomeSource;
use App\MerchantNormalizer;
use App\Models\Category;
use App\Models\MerchantRule;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ClassifyBreakdownTransaction
{
    public function __construct(
        private MerchantNormalizer $merchantNormalizer,
        private SaveMerchantRule $saveMerchantRule,
        private MatchingMerchantTransactions $history,
    ) {}

    public function handle(
        User $owner,
        Transaction $transaction,
        ?int $categoryId,
        ?IncomeSource $incomeSource,
        bool $applyToMatching,
    ): int {
        return DB::transaction(function () use ($owner, $transaction, $categoryId, $incomeSource, $applyToMatching): int {
            $currentTransaction = Transaction::query()
                ->whereBelongsTo($owner, 'owner')
                ->whereKey($transaction->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($applyToMatching && $currentTransaction->voided_at !== null) {
                throw ValidationException::withMessages(['apply_to_matching' => 'A Voided Transaction cannot start a Merchant Rule.']);
            }

            if ($currentTransaction->hasSpendingContribution()) {
                if ($applyToMatching && ! $currentTransaction->kind->supportsCategory()) {
                    throw ValidationException::withMessages(['apply_to_matching' => 'Debt interest Categories must be confirmed for each payment.']);
                }

                return $this->classifySpending(
                    $owner,
                    $currentTransaction,
                    $categoryId,
                    $applyToMatching,
                );
            }

            if ($currentTransaction->kind->value === 'income') {
                if ($incomeSource === null) {
                    throw ValidationException::withMessages([
                        'income_source' => 'Choose an Income Source.',
                    ]);
                }

                $currentTransaction->income_source = $incomeSource;
                $currentTransaction->save();

                return 1;
            }

            throw ValidationException::withMessages([
                'classification' => 'This Transaction has no editable classification.',
            ]);
        }, 3);
    }

    private function classifySpending(
        User $owner,
        Transaction $transaction,
        ?int $categoryId,
        bool $applyToMatching,
    ): int {
        $category = $categoryId === null
            ? null
            : Category::query()
                ->whereBelongsTo($owner, 'owner')
                ->whereKey($categoryId)
                ->whereNull('archived_at')
                ->lockForUpdate()
                ->first();

        if ($categoryId !== null && $category === null) {
            throw ValidationException::withMessages([
                'category_id' => 'Choose an active Category owned by you.',
            ]);
        }

        if (! $applyToMatching) {
            $transaction->category_id = $category?->id;
            $transaction->category_assignment_provenance = $category === null
                ? null
                : CategoryAssignmentProvenance::Owner;
            $transaction->merchant_rule_id = null;
            $transaction->save();

            return 1;
        }

        if ($category === null) {
            throw ValidationException::withMessages([
                'category_id' => 'Choose a Category before applying an exact merchant match.',
            ]);
        }

        $merchantKey = $this->merchantNormalizer->normalizeOrNull($transaction->description);

        if ($merchantKey === null) {
            throw ValidationException::withMessages([
                'apply_to_matching' => 'The Transaction description must contain searchable text to apply an exact merchant match.',
            ]);
        }

        $merchantRule = MerchantRule::query()
            ->whereBelongsTo($owner, 'owner')
            ->where('merchant_key', $merchantKey)
            ->where('transaction_kind', $transaction->kind)
            ->where('currency', $transaction->currency)
            ->lockForUpdate()
            ->first();

        $rule = $this->saveMerchantRule->handle(
            $owner, $transaction->description, $category->id, $transaction->kind, $transaction->currency, true, $merchantRule,
        );

        return $this->history->applyFromTransaction($owner, $rule, $transaction);
    }
}
