<?php

namespace App\Actions\Reporting;

use App\ExactInteger;
use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Collection;

final class NetSpendingAllocation
{
    /**
     * @param  Collection<int, Category>  $categoriesById
     * @return array<int|string, ExactInteger>
     */
    public function byTopLevelCategory(Transaction $transaction, Collection $categoriesById): array
    {
        $topLevelCategoryKeys = $categoriesById
            ->whereNull('parent_id')
            ->pluck('id')
            ->push('uncategorized')
            ->all();

        return collect($this->byCategory($transaction, $categoriesById))
            ->only($topLevelCategoryKeys)
            ->all();
    }

    /**
     * @param  Collection<int, Category>  $categoriesById
     * @return array<int|string, ExactInteger>
     */
    public function byCategory(Transaction $transaction, Collection $categoriesById, bool $rollUp = true): array
    {
        $direct = $this->directAmounts($transaction, $categoriesById->all());

        return $rollUp ? $this->rollUp($direct, $categoriesById->all()) : $direct;
    }

    public function bySelection(Transaction $transaction, array $categoriesById): array
    {
        $direct = $this->directAmounts($transaction, $categoriesById);
        $amounts = $this->rollUp($direct, $categoriesById);
        foreach ($direct as $key => $amount) {
            if (is_int($key)) {
                $amounts['direct:'.$key] = $amount;
            }
        }

        return $amounts;
    }

    private function rollUp(array $direct, array $categoriesById): array
    {
        $amounts = [];
        foreach ($direct as $id => $amount) {
            $amounts[$id] = ($amounts[$id] ?? ExactInteger::from(0))->add($amount);
            $parentId = $categoriesById[$id]->parent_id ?? null;
            if ($parentId !== null) {
                $amounts[$parentId] = ($amounts[$parentId] ?? ExactInteger::from(0))->add($amount);
            }
        }

        return $amounts;
    }

    private function directAmounts(Transaction $transaction, array $categoriesById): array
    {
        $allocations = [];
        if (! $transaction->hasSpendingContribution()) {
            return [];
        }
        $lineItems = $transaction->receiptBreakdown?->lineItems;

        if ($lineItems === null || $lineItems->isEmpty()) {
            $this->add(
                allocations: $allocations,
                categoryId: $transaction->category_id,
                amount: $transaction->netSpendingAmount(),
                categoriesById: $categoriesById,
            );

            return $allocations;
        }

        foreach ($lineItems as $lineItem) {
            $this->add(
                allocations: $allocations,
                categoryId: $lineItem->category_id,
                amount: $transaction->kind->netSpendingAmount($lineItem->line_total_minor),
                categoriesById: $categoriesById,
            );
        }

        return $allocations;
    }

    private function add(
        array &$allocations,
        ?int $categoryId,
        ExactInteger $amount,
        array $categoriesById,
    ): void {
        $key = isset($categoriesById[$categoryId]) ? $categoryId : 'uncategorized';
        $allocations[$key] = ($allocations[$key] ?? ExactInteger::from(0))->add($amount);
    }
}
