<?php

namespace App\Actions\Budgets;

use App\Actions\Categorization\ReadCategoryTaxonomy;
use App\Actions\Reporting\EquivalentPeriods;
use App\Actions\Reporting\NetSpendingAllocation;
use App\Actions\Reporting\ReportingPeriod;
use App\BudgetGroup;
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

    public function handle(User $owner, Currency $currency, ReportingPeriod $period): array
    {
        $today = CarbonImmutable::parse(now(config('app.reporting_timezone'))->toDateString(), config('app.timezone'));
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
        $effectiveLimits = [];
        $periodMonths = [];
        $categorySchedules = [];
        $index = 0;
        for ($date = $start->startOfMonth(); $date <= $period->dateTo; $date = $date->addMonth()) {
            $month = $date->format('Y-m');
            while (isset($changes[$index]) && $changes[$index]->month <= $month) {
                $change = $changes[$index++];
                if ($change->limit_minor > 0 && $categories->has($change->category_id)) {
                    $effectiveLimits[$change->category_id] = $change;
                } else {
                    unset($effectiveLimits[$change->category_id]);
                }
            }

            $inPeriod = $date->endOfMonth() >= $period->dateFrom;
            if ($inPeriod) {
                $periodMonths[] = $month;
            }
            foreach ($effectiveLimits as $id => $budget) {
                $series[$id]->plan($month, $budget->limit_minor);
                if ($inPeriod && ! isset($effectiveLimits[$categories[$id]->parent_id])) {
                    $summary->plan($month, $budget->limit_minor);
                }

                if ($inPeriod) {
                    $days = $date->endOfMonth()->min($period->dateTo)->day - $date->max($period->dateFrom)->day + 1;
                    $categorySchedules[$id][$month] = [
                        'id' => $budget->id,
                        'limit_minor' => (string) $budget->limit_minor,
                        'period_minor' => BudgetSeries::prorate(ExactInteger::from($budget->limit_minor), $days, $date->daysInMonth)->value(),
                    ];
                }
            }
        }

        $activeOptions = $this->taxonomy->activeOptions($owner);
        $uncovered = [];
        foreach ($this->spending($owner, $currency, $start, $period->dateTo->min($today), $categories) as [$day, $id, $amount]) {
            $date = $day->toDateString();
            $month = $day->format('Y-m');
            $parentId = $categories[$id]->parent_id;
            $series[$id]->spend($date, $amount);
            if ($parentId !== null) {
                $series[$parentId]->spend($date, $amount);
            }
            if ($day < $period->dateFrom) {
                continue;
            }
            $limited = isset($categorySchedules[$id][$month]);
            if (! $limited) {
                $uncovered[$id] = ($uncovered[$id] ?? ExactInteger::from(0))->add($amount);
                if ($parentId !== null) {
                    $uncovered[$parentId] = ($uncovered[$parentId] ?? ExactInteger::from(0))->add($amount);
                }
            }
            if ($limited || isset($categorySchedules[$parentId][$month]) || ($categorySchedules === [] && $categories[$parentId ?? $id]->archived_at === null)) {
                $summary->spend($date, $amount);
            }
        }

        $groups = $categories->map(fn (Category $category) => $category->budget_group
            ?? $categories[$category->parent_id]->budget_group
            ?? BudgetGroup::Unclassified->value);
        $classifications = [];
        $options = [];
        $unbudgeted = [];
        foreach ($activeOptions as $option) {
            $id = $option['id'];
            $classifications[] = [
                'id' => $id,
                'path' => $option['path'],
                'parent_id' => $option['parent_id'],
                'override' => $categories[$id]->budget_group,
                'group' => $groups[$id],
            ];
            if (! isset($categorySchedules[$id])) {
                $options[] = $option;
                $unbudgeted[] = [
                    'uncovered_minor' => isset($uncovered[$id]) ? $uncovered[$id]->value() : null,
                    'category' => ['id' => $id, 'path' => $option['path'], 'group' => $groups[$id], 'override' => $categories[$id]->budget_group],
                    ...$series[$id]->report($period, $today),
                    'history' => $series[$id]->history($period, $periods),
                ];
            }
        }

        $rows = [];
        foreach ($categorySchedules as $id => $schedule) {
            $category = $categories[$id];
            $parent = $category->parent_id === null ? null : $categories->get($category->parent_id);
            $rows[] = [
                'id' => reset($schedule)['id'],
                'monthly' => $schedule,
                'category' => [
                    'id' => $category->id,
                    'name' => $category->name,
                    'parent_budget_id' => isset($categorySchedules[$parent?->id]) ? reset($categorySchedules[$parent->id])['id'] : null,
                    'path' => $parent === null ? $category->name : $parent->name.' > '.$category->name,
                    'group' => $groups[$id],
                    'override' => $category->budget_group,
                    'archived' => $category->archived_at !== null,
                ],
                ...$series[$id]->report($period, $today),
                'history' => $series[$id]->history($period, $periods),
            ];
        }

        return [
            'group_options' => array_map(fn (BudgetGroup $group) => ['value' => $group->value, 'label' => $group->name], BudgetGroup::cases()),
            'classifications' => $classifications,
            'months' => $periodMonths,
            'currency' => $currency->value,
            'period' => $period->data(),
            'currency_filter' => $currency->value,
            'today' => $today->toDateString(),
            'summary' => $summary->report($period, $today),
            'budgets' => collect($rows)->sortBy('category.path', SORT_NATURAL | SORT_FLAG_CASE)->values()->all(),
            'category_options' => $options,
            'unbudgeted' => $unbudgeted,
        ];
    }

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
            foreach ($this->netSpendingAllocation->byCategory($transaction, $categories, rollUp: false) as $categoryId => $amount) {
                if (is_int($categoryId) && $categories->has($categoryId)) {
                    yield [$transaction->occurred_on, $categoryId, $amount];
                }
            }
        }
    }
}
