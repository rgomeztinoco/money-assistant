<?php

namespace App\Actions\Categorization;

use App\CategoryAssignmentProvenance;
use App\Currency;
use App\MerchantNormalizer;
use App\Models\MerchantRule;
use App\Models\Transaction;
use App\Models\User;
use App\TransactionKind;
use Illuminate\Database\Eloquent\Builder;

final class MatchingMerchantTransactions
{
    public function __construct(private MerchantNormalizer $merchantNormalizer) {}

    /**
     * @return array{count: int, transactions: list<array{id: int, occurred_on: string, description: string, amount_minor: string, currency: string, category: string|null}>}
     */
    public function preview(User $owner, string $merchant, ?TransactionKind $kind, ?Currency $currency, ?int $excludeRuleId = null, ?int $sourceId = null, ?int $categoryId = null): array
    {
        $count = 0;
        $transactions = [];

        $merchantKey = $this->merchantNormalizer->normalize($merchant);

        foreach ($this->candidates($owner, $kind, $currency, $excludeRuleId, $sourceId, $categoryId)->lazyById(200) as $transaction) {
            if (! $this->matches($transaction, $merchantKey)) {
                continue;
            }

            $count++;

            if (count($transactions) < 20) {
                $transactions[] = [
                    'id' => $transaction->id,
                    'occurred_on' => $transaction->occurred_on->toDateString(),
                    'description' => $transaction->description,
                    'amount_minor' => (string) $transaction->amount_minor,
                    'currency' => $transaction->currency->value,
                    'category' => $transaction->category?->name,
                ];
            }
        }

        return ['count' => $count, 'transactions' => $transactions];
    }

    public function applyFromTransaction(User $owner, MerchantRule $rule, Transaction $source): int
    {
        $this->assign($source, $rule);

        return 1 + $this->apply($owner, $rule, $source->id);
    }

    public function apply(User $owner, MerchantRule $rule, ?int $sourceId = null): int
    {
        $count = 0;
        $merchantKey = $rule->merchant_key;

        $this->candidates($owner, $rule->transaction_kind, $rule->currency, $rule->id, $sourceId, $rule->category_id)
            ->lockForUpdate()
            ->chunkById(200, function ($transactions) use ($rule, $merchantKey, &$count): void {
                foreach ($transactions as $transaction) {
                    if (! $this->matches($transaction, $merchantKey)) {
                        continue;
                    }

                    $this->assign($transaction, $rule);
                    $count++;
                }
            });

        return $count;
    }

    private function assign(Transaction $transaction, MerchantRule $rule): void
    {
        $transaction->category_id = $rule->category_id;
        $transaction->category_assignment_provenance = CategoryAssignmentProvenance::MerchantRule;
        $transaction->merchant_rule_id = $rule->id;
        $transaction->save();
    }

    /** @return Builder<Transaction> */
    private function candidates(User $owner, ?TransactionKind $kind, ?Currency $currency, ?int $excludeRuleId = null, ?int $sourceId = null, ?int $categoryId = null): Builder
    {
        return Transaction::query()
            ->whereBelongsTo($owner, 'owner')
            ->whereNull('voided_at')
            ->when($sourceId, fn (Builder $query) => $query->whereKeyNot($sourceId))
            ->when($categoryId, fn (Builder $query) => $query->where(fn (Builder $scope) => $scope
                ->whereNull('category_id')->orWhere('category_id', '!=', $categoryId)))
            ->whereIn('kind', [TransactionKind::Spending, TransactionKind::Refund])
            ->when($kind !== null, fn (Builder $query) => $query->where('kind', $kind))
            ->when($currency !== null, fn (Builder $query) => $query->where('currency', $currency))
            ->when($excludeRuleId !== null, fn (Builder $query) => $query->where(fn (Builder $scope) => $scope
                ->whereNull('merchant_rule_id')
                ->orWhere('merchant_rule_id', '!=', $excludeRuleId)))
            ->whereDoesntHave('receiptBreakdown')
            ->with('category:id,name')
            ->orderBy('id');
    }

    private function matches(Transaction $transaction, string $merchantKey): bool
    {
        return $this->merchantNormalizer->normalizeOrNull($transaction->description)
            === $merchantKey;
    }
}
