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
        $data = $this->calculate($owner, $currency, $period, $period->dateFrom, $bills, false);
        $rows = [];
        foreach (array_keys($data['categorySchedules']) as $id) {
            $category = $data['categories'][$id];
            $parent = $data['categories']->get($category->parent_id);
            $report = $data['series'][$id]->report($period, $data['today']);
            $rows[] = ['name' => $parent === null ? $category->name : $parent->name.' > '.$category->name, 'available_minor' => $report['available_minor']];
        }
        usort($rows, fn (array $a, array $b) => bccomp($a['available_minor'], $b['available_minor']));

        $report = $data['summary']->report($period, $data['today']);

        return [
            'currency' => $currency->value,
            ...Arr::only($report, ['actual_minor', 'available_minor', 'planned_minor', 'limit_minor', 'daily', 'recurring_paid_minor', 'unpaid_minor']),
            ...$data['spending']->totals($report),
            'categories' => $rows,
        ];
    }

    public function handle(User $owner, Currency $currency, ReportingPeriod $period): array
    {
        $periods = EquivalentPeriods::forPeriod($period, 12);
        $start = $periods->all()[$periods->comparisonCount()][0]->max(CarbonImmutable::parse('0001-01-01'));
        [
            'categories' => $categories,
            'categorySchedules' => $categorySchedules,
            'series' => $series,
            'mixed' => $mixed,
            'spending' => $spending,
            'summary' => $summary,
            'today' => $today,
            'uncovered' => $uncovered,
            'periodMonths' => $periodMonths,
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
                'transactions' => $mixed[$id] ?? null,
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

        $report = $summary->report($period, $today);

        return [
            'group_options' => array_map(fn (BudgetGroup $group) => ['value' => $group->value, 'label' => $group->name], BudgetGroup::cases()),
            'classifications' => $classifications,
            'months' => $periodMonths, 'editor_months' => $series->map(fn (BudgetSeries $s) => $s->editorMonths($periodMonths, $today)),
            'currency' => $currency->value,
            'period' => $period->data(),
            'currency_filter' => $currency->value,
            'today' => $today->toDateString(),
            'summary' => [
                ...$report,
                ...$spending->totals($report),
                ...$spending->details($categories->all(), $periods),
            ],
            'budgets' => collect($rows)->sortBy('category.path', SORT_NATURAL | SORT_FLAG_CASE)->values()->all(),
            'category_options' => $options,
            'unbudgeted' => $unbudgeted,
        ];
    }

    private function calculate(User $owner, Currency $currency, ReportingPeriod $period, CarbonImmutable $start, array $bills, bool $withDetails = true): array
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

        $spending = new BudgetSpending($period, $withDetails);
        $uncovered = [];
        $commitments = [];
        $matched = [];
        $automatic = [];
        $from = $period->dateFrom->toDateString();
        $to = $period->dateTo->toDateString();
        $historyStart = $start->toDateString();
        foreach (BudgetCommitments::items($bills, $currency, $period, $today) as $item) {
            $date = $item['date'];
            $budgetDate = $item['budget_date'];
            $month = substr($budgetDate, 0, 7);
            $id = $item['category_id'];
            if ($item['transaction_id']) {
                $matched[$item['transaction_id']] = $id;
            }
            if (! $categories->has($id) || ($budgetDate < $historyStart && $date < $historyStart)) {
                continue;
            }
            $parentId = $categories[$id]->parent_id;
            $auto = ! $series[$id]->hasManualLimit($month) && ($parentId === null || ! $series[$parentId]->hasManualLimit($month));
            $commitments[] = [$item, $auto];
            if ($auto) {
                $expected = ExactInteger::from($item['expected_minor']);
                $dueInPeriod = $budgetDate >= $from && $budgetDate <= $to;
                foreach (array_filter([$id, $parentId]) as $targetId) {
                    $automatic[$targetId][$month]['total'] = ($automatic[$targetId][$month]['total'] ?? ExactInteger::from(0))->add($expected);
                    if ($dueInPeriod) {
                        $automatic[$targetId][$month]['period'] = ($automatic[$targetId][$month]['period'] ?? ExactInteger::from(0))->add($expected);
                    }
                }
                $automatic[$id][$month]['direct'] = true;
            }
        }
        foreach ($automatic as $id => $months) {
            foreach ($months as $month => $allocation) {
                if (isset($allocation['direct'], $allocation['total'], $allocation['period'])) {
                    $categorySchedules[$id][$month] = ['id' => -$id, 'automatic' => true, 'limit_minor' => $allocation['total']->value(), 'period_minor' => $allocation['period']->value()];
                }
            }
        }
        $hasLimit = fn (?int $id, string $month) => $id !== null && ($series[$id]->hasManualLimit($month) || isset($automatic[$id][$month]['direct']));
        $covered = fn (?int $id, string $month) => $hasLimit($id, $month) || $hasLimit($categories[$id]->parent_id ?? null, $month);
        $indirect = [];
        foreach ($commitments as [$item, $auto]) {
            $id = $item['category_id'];
            $date = $item['date'];
            $parentId = $categories[$id]->parent_id;
            $item['outside'] = ! $covered($id, substr($date, 0, 7));
            $series[$id]->includeCommitment($item, $auto);
            $summary->includeCommitment($item, $auto);
            if ($parentId !== null) {
                $series[$parentId]->includeCommitment($item, $auto && isset($automatic[$parentId][substr($item['budget_date'], 0, 7)]['direct']));
            }
            $amount = ExactInteger::from($item['amount_minor']);
            if ($item['status'] === 'paid') {
                if ($item['indirect'] ?? false) {
                    $indirect[] = new BudgetEntry($date, $id, $amount, $item['name'], recurring: true, installment: true);
                }

                continue;
            }
            $overdue = $item['status'] === 'overdue' && $date >= $from && $date <= $to;
            if (! $item['outside']) {
                $summary->reserve($date, $amount, $overdue);
            } elseif ($overdue) {
                $spending->overdue($amount);
            }
            foreach (array_filter([$id, $categories[$id]->parent_id]) as $target) {
                if (! isset($categorySchedules[$target]) || $hasLimit($target, substr($date, 0, 7))) {
                    $series[$target]->reserve($date, $amount, $overdue);
                }
            }
        }

        $mixed = [];
        if ($withDetails && count($periodMonths) > 1) {
            foreach ($categorySchedules as $id => $schedule) {
                if (count($schedule) < count($periodMonths)) {
                    $mixed[$id] = [];
                }
            }
        }
        $charges = $this->spending($owner, $currency, $start, $period->dateTo->endOfMonth()->min($today), $categories, $matched);
        foreach ([$charges, $indirect] as $entries) {
            foreach ($entries as $entry) {
                $date = $entry->date;
                $id = $entry->categoryId;
                $amount = $entry->amount;
                $month = substr($date, 0, 7);
                $limited = $covered($id, $month);
                $spending->record($entry, $limited);
                if ($entry->financed) {
                    continue;
                }
                $inside = $date >= $from && $date <= $to;
                if ($inside && $limited) {
                    $summary->spend($date, $amount, $entry->recurring);
                }
                foreach (array_filter([$id, $categories[$id]->parent_id ?? null]) as $target) {
                    if ($withDetails && in_array($month, $periodMonths, true)) {
                        $series[$target]->includeEditorSpending($month, $amount);
                    }
                    if (! isset($categorySchedules[$target]) || $hasLimit($target, $month)) {
                        $series[$target]->spend($date, $amount, $entry->recurring);
                        if ($inside && isset($mixed[$target])) {
                            $mixed[$target][] = $entry->details();
                        }
                    }
                    if ($inside && ! $limited) {
                        $uncovered[$target] = ($uncovered[$target] ?? ExactInteger::from(0))->add($amount);
                    }
                }
            }
        }

        foreach ($mixed as $id => $entries) {
            usort($entries, fn (array $a, array $b) => $b['date'] <=> $a['date']);
            $mixed[$id] = $entries;
        }

        return compact('mixed', 'spending', 'categories', 'categorySchedules', 'series', 'summary', 'today', 'uncovered', 'periodMonths');
    }

    private function spending(
        User $owner,
        Currency $currency,
        CarbonImmutable $from,
        CarbonImmutable $to,
        Collection $categories, array $matched,
    ): \Generator {
        $financed = Debt::query()->whereBelongsTo($owner, 'owner')->whereNotNull('purchase_id')->pluck('purchase_id')->flip();
        $transactions = Transaction::query()
            ->whereBelongsTo($owner, 'owner')
            ->where('currency', $currency)
            ->whereNull('voided_at')
            ->whereHasSpendingContribution()
            ->whereBetween('occurred_on', [$from->toDateString(), $to->toDateString()])
            ->with([
                'debtEntry',
                'recurringExpense:id,category_id,currency',
                'receiptBreakdown:id,transaction_id',
                'receiptBreakdown.lineItems:id,receipt_breakdown_id,category_id,line_total_minor',
            ])
            ->select(['id', 'description', 'occurred_on', 'amount_minor', 'direction', 'kind', 'category_id', 'recurring_expense_id'])
            ->lazyById();

        foreach ($transactions as $transaction) {
            foreach ($this->netSpendingAllocation->byCategory($transaction, $categories, rollUp: false) as $categoryId => $amount) {
                if ($categoryId === 'uncategorized') {
                    $plan = $transaction->recurringExpense;
                    $categoryId = $matched[$transaction->id] ?? ($plan?->currency === $currency ? $plan->category_id : null);
                }
                yield new BudgetEntry(
                    $transaction->occurred_on->toDateString(),
                    $categories->has($categoryId) ? $categoryId : null,
                    $amount,
                    $transaction->description ?? '',
                    recurring: array_key_exists($transaction->id, $matched),
                    financed: $financed->has($transaction->id),
                );
            }
        }
    }
}
