<?php

namespace App\Actions\Budgets;

use App\Actions\Categorization\ReadCategoryTaxonomy;
use App\Actions\Reporting\EquivalentPeriods;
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
    public function handle(User $owner, Currency $currency, ReportingPeriod $period): array
    {
        $today = ReportingPeriod::today();
        $periods = EquivalentPeriods::forPeriod($period, 12);
        $start = $periods->all()[$periods->comparisonCount()][0]->max(CarbonImmutable::parse('0001-01-01'));
        $categories = Category::query()
            ->whereBelongsTo($owner, 'owner')
            ->get(['id', 'parent_id', 'name', 'archived_at', 'budget_group'])
            ->keyBy('id');
        $changes = Budget::query()
            ->whereBelongsTo($owner, 'owner')
            ->where('currency', $currency)
            ->where('month', '<=', $period->dateTo->format('Y-m'))
            ->orderBy('month')
            ->get();
        $series = $categories->map(fn () => new BudgetSeries);
        $summary = new BudgetSeries;
        $active = [];
        $months = [];
        $monthly = [];
        $monthlyRoots = [];
        $index = 0;
        for ($date = $start->startOfMonth(); $date <= $period->dateTo; $date = $date->addMonth()) {
            $month = $date->format('Y-m');
            while (isset($changes[$index]) && $changes[$index]->month <= $month) {
                $change = $changes[$index++];
                if ($change->limit_minor > 0 && $categories->has($change->category_id)) {
                    $active[$change->category_id] = $change;
                } else {
                    unset($active[$change->category_id]);
                }
            }

            $inPeriod = $date->endOfMonth() >= $period->dateFrom;
            if ($inPeriod) {
                $months[] = $month;
            }
            foreach ($active as $id => $budget) {
                $series[$id]->plan($month, $budget->limit_minor);
                if (! isset($active[$categories[$id]->parent_id])) {
                    $summary->plan($month, $budget->limit_minor);
                    $monthlyRoots[$month][$id] = true;
                }

                if ($inPeriod) {
                    $days = $date->endOfMonth()->min($period->dateTo)->day - $date->max($period->dateFrom)->day + 1;
                    $monthly[$id][$month] = [
                        'id' => $budget->id,
                        'limit_minor' => (string) $budget->limit_minor,
                        'period_minor' => BudgetSeries::prorate(ExactInteger::from($budget->limit_minor), $days, $date->daysInMonth)->value(),
                    ];
                }
            }
        }

        $included = [];
        foreach ($periods->all() as $periodIndex => [$from, $to]) {
            for ($cursor = $from->startOfMonth(); $cursor <= $to; $cursor = $cursor->addMonth()) {
                foreach ($monthlyRoots[$cursor->format('Y-m')] ?? [] as $id => $_) {
                    $included[$periodIndex][$id] = true;
                }
            }
            foreach (array_keys($included[$periodIndex] ?? []) as $id) {
                if (isset($included[$periodIndex][$categories[$id]->parent_id])) {
                    unset($included[$periodIndex][$id]);
                }
            }
        }

        $activeOptions = $this->taxonomy->activeOptions($owner);
        $topLevel = array_column(array_filter($activeOptions, fn ($option) => $option['parent_id'] === null), 'id', 'id');
        foreach ($this->spending($owner, $currency, $start, $period->dateTo->min($today), $categories) as [$day, $id, $amount]) {
            $date = $day->toDateString();
            $series[$id]->spend($date, $amount);
            $counted = $included[$periods->indexOf($day)] ?? $topLevel;
            if (isset($counted[$id])) {
                $summary->spend($date, $amount);
            }
        }

        $groups = $categories->map(fn (Category $category) => $category->budget_group
            ?? $categories[$category->parent_id]->budget_group
            ?? 'unclassified');
        $classifications = [];
        $options = [];
        $startingCategories = [];
        foreach ($activeOptions as $option) {
            $id = $option['id'];
            $classifications[] = [
                'id' => $id,
                'path' => $option['path'],
                'parent_id' => $option['parent_id'],
                'override' => $categories[$id]->budget_group,
                'group' => $groups[$id],
            ];
            if (! isset($monthly[$id])) {
                $options[] = $option;
            }
            if ($monthly === []) {
                $spent = $series[$id]->spent($period->dateFrom, $period->dateTo);
                if ($spent->value() !== '0') {
                    $startingCategories[] = ['id' => $id, 'path' => $option['path'], 'actual_minor' => $spent->value()];
                }
            }
        }

        $rows = [];
        foreach ($monthly as $id => $schedule) {
            $category = $categories[$id];
            $parent = $category->parent_id === null ? null : $categories->get($category->parent_id);
            $rows[] = [
                'id' => reset($schedule)['id'],
                'monthly' => $schedule,
                'category' => [
                    'id' => $category->id,
                    'name' => $category->name,
                    'parent_budget_id' => isset($monthly[$parent?->id]) ? reset($monthly[$parent->id])['id'] : null,
                    'path' => $parent === null ? $category->name : $parent->name.' > '.$category->name,
                    'group' => $groups[$id],
                    'archived' => $category->archived_at !== null,
                ],
                ...$series[$id]->report($period, $periods, $today),
            ];
        }

        return [
            'classifications' => $classifications,
            'months' => $months,
            'currency' => $currency->value,
            'period' => $period->data(),
            'currency_filter' => $currency->value,
            'today' => $today->toDateString(),
            'summary' => $summary->report($period, $periods, $today),
            'budgets' => collect($rows)->sortBy('category.path', SORT_NATURAL | SORT_FLAG_CASE)->values()->all(),
            'category_options' => $options,
            'starting_categories' => $startingCategories,
        ];
    }

    /**
     * @param  Collection<int, Category>  $categories
     * @return \Generator<int, array{CarbonImmutable, int, ExactInteger}>
     */
    private function spending(
        User $owner,
        Currency $currency,
        CarbonImmutable $from,
        CarbonImmutable $to,
        Collection $categories,
    ): \Generator {
        $transactions = Transaction::query()
            ->whereBelongsTo($owner, 'owner')
            ->where('currency', $currency)
            ->whereNull('voided_at')
            ->whereHasSpendingContribution()
            ->whereBetween('occurred_on', [$from->toDateString(), $to->toDateString()])
            ->with([
                'debtEntry',
                'receiptBreakdown:id,transaction_id',
                'receiptBreakdown.lineItems:id,receipt_breakdown_id,category_id,line_total_minor',
            ])
            ->select(['id', 'occurred_on', 'amount_minor', 'direction', 'kind', 'category_id'])
            ->lazyById();

        foreach ($transactions as $transaction) {
            foreach ($this->netSpendingAllocation->byCategory($transaction, $categories) as $categoryId => $amount) {
                if (is_int($categoryId) && $categories->has($categoryId)) {
                    yield [$transaction->occurred_on, $categoryId, $amount];
                }
            }
        }
    }
}
