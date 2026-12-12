<?php

namespace App\Actions\Budgets;

use App\Actions\Categorization\ReadCategoryTaxonomy;
use App\Actions\Reporting\NetSpendingAllocation;
use App\Actions\Reporting\ReportingPeriod;
use App\Currency;
use App\ExactInteger;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

final class ReadBudgets
{
    public function __construct(
        private NetSpendingAllocation $netSpendingAllocation,
        private ReadCategoryTaxonomy $taxonomy,
    ) {}

    /** @return array<string, mixed> */
    public function handle(User $owner, Currency $currency, ?string $month): array
    {
        $today = ReportingPeriod::today();
        $currentMonth = $today->format('Y-m');
        $month ??= $currentMonth;
        $period = ReportingPeriod::fromFilters(['period' => 'month', 'anchor' => $month.'-01']);
        $weeks = $this->weeks($period);
        $budgets = Budget::query()
            ->whereBelongsTo($owner, 'owner')
            ->where('month', $month)
            ->where('currency', $currency)
            ->get()
            ->keyBy('category_id');
        $categories = Category::query()
            ->whereBelongsTo($owner, 'owner')
            ->get(['id', 'parent_id', 'name', 'archived_at'])
            ->keyBy('id');
        $budgets = $budgets->intersectByKeys($categories);

        $elapsedPeriod = $period->elapsedThrough($today);
        $actuals = $elapsedPeriod === null || $budgets->isEmpty()
            ? []
            : $this->actuals($owner, $currency, $elapsedPeriod, $categories, $budgets);
        $zero = ExactInteger::from(0);

        $rows = $budgets->map(function (Budget $budget) use ($actuals, $weeks, $categories, $zero): array {
            $category = $categories[$budget->category_id];
            $parent = $category->parent_id === null ? null : $categories->get($category->parent_id);
            $total = $zero;
            $weeklyActuals = [];
            foreach (array_keys($weeks) as $week) {
                $spent = $actuals[$budget->category_id][$week] ?? $zero;
                $weeklyActuals[] = $spent->value();
                $total = $total->add($spent);
            }
            $limit = ExactInteger::from($budget->limit_minor);

            return [
                'id' => $budget->id,
                'category' => [
                    'path' => $parent === null ? $category->name : $parent->name.' > '.$category->name,
                    'archived' => $category->archived_at !== null,
                ],
                'limit_minor' => $limit->value(),
                'actual_minor' => $total->value(),
                'remaining_minor' => $limit->subtract($total)->value(),
                'weekly_actuals_minor' => $weeklyActuals,
            ];
        });

        return [
            'month' => $month,
            'current_month' => $currentMonth,
            'currency' => $currency->value,
            'weeks' => array_values($weeks),
            'budgets' => $rows->sortBy('category.path', SORT_NATURAL | SORT_FLAG_CASE)->values()->all(),
            'category_options' => array_values(array_filter(
                $this->taxonomy->activeOptions($owner),
                fn (array $option): bool => ! $budgets->has($option['id']),
            )),
        ];
    }

    /** @return array<string, array{date_from: string, date_to: string}> */
    private function weeks(ReportingPeriod $period): array
    {
        $weeks = [];

        for ($monday = $period->dateFrom->startOfWeek(CarbonImmutable::MONDAY); $monday <= $period->dateTo; $monday = $monday->addWeek()) {
            $weeks[$monday->toDateString()] = [
                'date_from' => $monday->max($period->dateFrom)->toDateString(),
                'date_to' => $monday->endOfWeek(CarbonImmutable::SUNDAY)->min($period->dateTo)->toDateString(),
            ];
        }

        return $weeks;
    }

    /**
     * @param  Collection<int, Category>  $categories
     * @param  Collection<int, Budget>  $budgets
     * @return array<int, array<string, ExactInteger>>
     */
    private function actuals(
        User $owner,
        Currency $currency,
        ReportingPeriod $period,
        Collection $categories,
        Collection $budgets,
    ): array {
        $transactions = Transaction::query()
            ->whereBelongsTo($owner, 'owner')
            ->where('currency', $currency)
            ->whereNull('voided_at')
            ->whereHasSpendingContribution()
            ->whereBetween('occurred_on', [$period->dateFrom->toDateString(), $period->dateTo->toDateString()])
            ->with([
                'debtEntry',
                'receiptBreakdown:id,transaction_id',
                'receiptBreakdown.lineItems:id,receipt_breakdown_id,category_id,line_total_minor',
            ])
            ->select(['id', 'occurred_on', 'amount_minor', 'direction', 'kind', 'category_id'])
            ->lazyById();

        $actuals = [];
        $zero = ExactInteger::from(0);
        foreach ($transactions as $transaction) {
            $week = $transaction->occurred_on->startOfWeek(CarbonImmutable::MONDAY)->toDateString();
            foreach ($this->netSpendingAllocation->byCategory($transaction, $categories) as $categoryId => $amount) {
                if (is_int($categoryId) && $budgets->has($categoryId)) {
                    $actuals[$categoryId][$week] = ($actuals[$categoryId][$week] ?? $zero)->add($amount);
                }
            }
        }

        return $actuals;
    }
}
