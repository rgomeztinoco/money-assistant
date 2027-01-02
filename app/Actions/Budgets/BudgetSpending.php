<?php

namespace App\Actions\Budgets;

use App\Actions\Reporting\EquivalentPeriods;
use App\Actions\Reporting\ReportingPeriod;
use App\ExactInteger;

final class BudgetSpending
{
    private BudgetSeries $outside;

    private array $byCategory = [];

    private array $transactions = [];

    private ExactInteger $covered;

    private ExactInteger $purchases;

    private ExactInteger $outsideTotal;

    private ExactInteger $uncategorized;

    private ExactInteger $financed;

    private ExactInteger $installments;

    private ExactInteger $outsideOverdue;

    public function __construct(private ReportingPeriod $period, private bool $withDetails)
    {
        $this->outside = new BudgetSeries;
        $this->covered = $this->purchases = $this->outsideTotal = $this->uncategorized = $this->financed = $this->installments = $this->outsideOverdue = ExactInteger::from(0);
    }

    public function overdue(ExactInteger $amount): void
    {
        $this->outsideOverdue = $this->outsideOverdue->add($amount);
    }

    public function record(BudgetEntry $entry, bool $covered): void
    {
        $date = $entry->date;
        $id = $entry->categoryId;
        $amount = $entry->amount;
        if (! $covered && $id !== null && ! $entry->financed && $this->withDetails) {
            $this->outside->spend($date, $amount, false);
            $this->byCategory[$id] ??= new BudgetSeries;
            $this->byCategory[$id]->spend($date, $amount, false);
        }
        if ($date < $this->period->dateFrom->toDateString() || $date > $this->period->dateTo->toDateString()) {
            return;
        }
        if ($entry->financed) {
            $this->financed = $this->financed->add($amount);

            return;
        }
        if ($entry->installment) {
            $this->installments = $this->installments->add($amount);
        }
        if ($amount->compare(ExactInteger::from(0)) > 0) {
            $this->purchases = $this->purchases->add($amount);
            if ($covered) {
                $this->covered = $this->covered->add($amount);
            }
        }
        if ($id === null) {
            $this->uncategorized = $this->uncategorized->add($amount);
        } elseif (! $covered) {
            $this->outsideTotal = $this->outsideTotal->add($amount);
            if ($this->withDetails) {
                $this->transactions[$id][] = $entry->details();
            }
        }
    }

    public function totals(array $report): array
    {
        $total = ExactInteger::from($report['actual_minor'])->add($this->outsideTotal)->add($this->uncategorized);
        $coverage = $this->purchases->value() === '0' || $report['limit_minor'] === null ? null
            : (int) $this->covered->multiply(ExactInteger::from(100))->add($this->purchases->divide(ExactInteger::from(2)))->divide($this->purchases)->value();

        return [
            'outside_minor' => $this->outsideTotal->value(),
            'outside_overdue_minor' => $this->outsideOverdue->value(),
            'uncategorized_minor' => $this->uncategorized->value(),
            'coverage_percent' => $coverage,
            'total_minor' => $total->value(),
            'net_spending_minor' => $total->add($this->financed)->subtract($this->installments)->value(),
            'financed_minor' => $this->financed->value(),
            'installments_minor' => $this->installments->value(),
        ];
    }

    public function details(array $categories, EquivalentPeriods $periods): array
    {
        $rows = [];
        foreach ($this->transactions as $id => $transactions) {
            $category = $categories[$id];
            $parent = $categories[$category->parent_id] ?? null;
            usort($transactions, fn (array $a, array $b) => $b['date'] <=> $a['date']);
            $rows[] = [
                'category_id' => $id,
                'path' => $parent ? $parent->name.' > '.$category->name : $category->name,
                'amount_minor' => $this->byCategory[$id]->spent($this->period->dateFrom, $this->period->dateTo)?->value(),
                'transactions' => $transactions,
                'history' => $this->byCategory[$id]->history($this->period, $periods),
            ];
        }
        usort($rows, fn (array $a, array $b) => bccomp($b['amount_minor'], $a['amount_minor']));

        return ['outside' => $rows, 'outside_history' => $this->outside->history($this->period, $periods)];
    }
}
