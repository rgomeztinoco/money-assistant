<?php

namespace App\Actions\Budgets;

use App\Actions\Categorization\ReadCategoryTaxonomy;
use App\Actions\RecurringExpenses\ReadOccurrences;
use App\Actions\Reporting\EquivalentPeriods;
use App\Actions\Reporting\NetSpendingAllocation;
use App\Actions\Reporting\ReportingPeriod;
use App\BudgetGroup;
use App\Currency;
use App\ExactInteger;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Debt;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;

final class ReadBudgets
{
    public function __construct(
        private NetSpendingAllocation $netSpendingAllocation,
        private ReadCategoryTaxonomy $taxonomy,
        private ReadOccurrences $occurrences,
    ) {}

    public function snapshot(User $owner, Currency $currency, ReportingPeriod $period, array $bills): array
    {
        $data = $this->calculate($owner, $currency, $period, $period->dateFrom, $bills);
        $rows = [];
        foreach (array_keys($data['categorySchedules']) as $id) {
            $category = $data['categories'][$id];
            $parent = $data['categories']->get($category->parent_id);
            $report = $data['series'][$id]->report($period, $data['today']);
            $rows[] = ['name' => $parent === null ? $category->name : $parent->name.' > '.$category->name, 'available_minor' => $report['available_minor']];
        }
        usort($rows, fn (array $a, array $b) => bccomp($a['available_minor'], $b['available_minor']));

        return [
            'currency' => $currency->value,
            ...Arr::only($data['summary']->report($period, $data['today']), ['actual_minor', 'available_minor', 'planned_minor', 'limit_minor']),
            'categories' => $rows,
        ];
    }

    public function handle(User $owner, Currency $currency, ReportingPeriod $period): array
    {
        $periods = EquivalentPeriods::forPeriod($period, 12);
        $start = $periods->all()[$periods->comparisonCount()][0]->max(CarbonImmutable::parse('0001-01-01'));
        [
            'categories' => $categories,'categorySchedules' => $categorySchedules,'series' => $series,
            'summary' => $summary,'today' => $today,'uncovered' => $uncovered,'periodMonths' => $periodMonths,
        ] = $this->calculate($owner, $currency, $period, $start, $this->occurrences->handle($owner, $period->dateTo->endOfMonth()));
        $activeOptions = $this->taxonomy->activeOptions($owner);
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
            'months' => $periodMonths, 'editor_months' => $series->map(fn (BudgetSeries $s) => $s->editorMonths($periodMonths)),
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

    private function calculate(User $owner, Currency $currency, ReportingPeriod $period, CarbonImmutable $start, array $bills): array
    {
        $today = CarbonImmutable::parse(now(config('app.reporting_timezone'))->toDateString(), config('app.timezone'));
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

        $uncovered = [];
        $matched = [];
        $items = iterator_to_array(BudgetCommitments::items($bills, $currency, $period, $today));
        $manual = $categorySchedules;
        $automatic = [];
        foreach ($items as $item) {
            $date = $item['date'];
            $month = substr($date, 0, 7);
            $id = $item['category_id'];
            if ($item['transaction_id']) {
                $matched[$item['transaction_id']] = $id;
            }
            if (! $categories->has($id) || ! in_array($month, $periodMonths, true)) {
                continue;
            }
            $parentId = $categories[$id]->parent_id;
            $auto = ! isset($manual[$id][$month]) && ! isset($manual[$parentId][$month]);
            $amount = ExactInteger::from($item['amount_minor']);
            $inside = $date >= $period->dateFrom->toDateString() && $date <= $period->dateTo->toDateString();
            if ($auto) {
                foreach (array_filter([$id, $parentId]) as $targetId) {
                    $automatic[$targetId][$month]['total'] = ($automatic[$targetId][$month]['total'] ?? ExactInteger::from(0))->add($amount);
                    if ($inside) {
                        $automatic[$targetId][$month]['period'] = ($automatic[$targetId][$month]['period'] ?? ExactInteger::from(0))->add($amount);
                    }
                }
                if ($inside) {
                    $automatic[$id][$month]['direct'] = true;
                }
            }
            foreach (array_filter([$series[$id], $series[$parentId] ?? null, $summary]) as $target) {
                $target->includeCommitment($item, $auto);
                if ($item['status'] !== 'paid') {
                    $target->reserve($date, $amount, $item['status'] === 'overdue' && $inside);
                } elseif ($item['indirect'] ?? false) {
                    $target->spend($date, $amount, true);
                }
            }
        }
        foreach ($automatic as $id => $months) {
            foreach ($months as $month => $allocation) {
                if (isset($allocation['direct'], $allocation['total'], $allocation['period'])) {
                    $categorySchedules[$id][$month] = ['id' => -$id, 'automatic' => true, 'limit_minor' => $allocation['total']->value(), 'period_minor' => $allocation['period']->value()];
                }
            }
        }
        foreach ($this->spending($owner, $currency, $start, $period->dateTo->endOfMonth()->min($today), $categories, $matched) as [$day, $id, $amount, $transactionId, $linked]) {
            $recurring = $linked || array_key_exists($transactionId, $matched);
            $date = $day->toDateString();
            $month = $day->format('Y-m');
            $parentId = $categories[$id]->parent_id;
            $series[$id]->spend($date, $amount, $recurring);
            if ($parentId !== null) {
                $series[$parentId]->spend($date, $amount, $recurring);
            }
            if ($day < $period->dateFrom || $day > $period->dateTo) {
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
                $summary->spend($date, $amount, $recurring);
            }
        }

        return compact('categories', 'categorySchedules', 'series', 'summary', 'today', 'uncovered', 'periodMonths');
    }

    private function spending(
        User $owner,
        Currency $currency,
        CarbonImmutable $from,
        CarbonImmutable $to,
        Collection $categories, array $matched,
    ): \Generator {
        $transactions = Transaction::query()
            ->whereBelongsTo($owner, 'owner')
            ->where('currency', $currency)
            ->whereNull('voided_at')
            ->whereHasSpendingContribution()
            ->whereNotIn('id', Debt::query()->whereBelongsTo($owner, 'owner')->whereNotNull('purchase_id')->select('purchase_id'))
            ->whereBetween('occurred_on', [$from->toDateString(), $to->toDateString()])
            ->with([
                'debtEntry',
                'receiptBreakdown:id,transaction_id',
                'receiptBreakdown.lineItems:id,receipt_breakdown_id,category_id,line_total_minor',
            ])
            ->select(['id', 'occurred_on', 'amount_minor', 'direction', 'kind', 'category_id', 'recurring_expense_id'])
            ->lazyById();

        foreach ($transactions as $transaction) {
            foreach ($this->netSpendingAllocation->byCategory($transaction, $categories, rollUp: false) as $categoryId => $amount) {
                if ($categoryId === 'uncategorized') {
                    $categoryId = $matched[$transaction->id] ?? null;
                }
                if (is_int($categoryId) && $categories->has($categoryId)) {
                    yield [$transaction->occurred_on, $categoryId, $amount, $transaction->id, $transaction->recurring_expense_id !== null];
                }
            }
        }
    }
}
