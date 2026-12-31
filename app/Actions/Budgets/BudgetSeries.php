<?php

namespace App\Actions\Budgets;

use App\Actions\Reporting\EquivalentPeriods;
use App\Actions\Reporting\ReportingPeriod;
use App\ExactInteger;
use Carbon\CarbonImmutable;

final class BudgetSeries
{
    private array $limits = [];

    private array $spending = [];

    private array $planned = [];

    private ?ExactInteger $overdue = null;

    private array $recurringPaid = [];

    public function reserve(string $date, ExactInteger $amount, bool $overdue): void
    {
        if ($overdue) {
            $this->overdue = ($this->overdue ?? ExactInteger::from(0))->add($amount);
        }
        $this->planned[$date] = ($this->planned[$date] ?? ExactInteger::from(0))->add($amount);
    }

    public function plan(string $month, int $amount): void
    {
        $this->limits[$month][] = ExactInteger::from($amount);
    }

    public function spend(string $date, ExactInteger $amount, bool $recurring): void
    {
        if ($recurring) {
            $this->recurringPaid[$date] = ($this->recurringPaid[$date] ?? ExactInteger::from(0))->add($amount);
        }
        $this->spending[$date] = ($this->spending[$date] ?? ExactInteger::from(0))->add($amount);
    }

    private function spent(CarbonImmutable $from, CarbonImmutable $to): ?ExactInteger
    {
        $start = $from->toDateString();
        $end = $to->toDateString();
        $total = null;
        foreach ($this->spending as $date => $amount) {
            if ($date >= $start && $date <= $end) {
                $total = ($total ?? ExactInteger::from(0))->add($amount);
            }
        }

        return $total;
    }

    public static function prorate(ExactInteger $limit, int $days, int $monthDays): ExactInteger
    {
        return $limit->multiply(ExactInteger::from($days))
            ->add(ExactInteger::from(intdiv($monthDays, 2)))
            ->divide(ExactInteger::from($monthDays));
    }

    private function allowance(CarbonImmutable $from, CarbonImmutable $to): ExactInteger
    {
        $total = ExactInteger::from(0);
        $days = $to->day - $from->day + 1;
        foreach ($this->limits[$from->format('Y-m')] ?? [] as $amount) {
            $total = $total->add(self::prorate($amount, $days, $from->daysInMonth));
        }

        return $total;
    }

    private function limit(CarbonImmutable $from, CarbonImmutable $to): ?ExactInteger
    {
        $total = null;
        for ($cursor = $from; $cursor <= $to; $cursor = $cursor->startOfMonth()->addMonth()) {
            if (isset($this->limits[$cursor->format('Y-m')])) {
                $total = ($total ?? ExactInteger::from(0))->add($this->allowance($cursor, $cursor->endOfMonth()->min($to)));
            }
        }

        return $total;
    }

    public function history(ReportingPeriod $period, EquivalentPeriods $periods): array
    {
        $history = [];
        foreach (array_reverse($periods->comparisons()) as [$from, $to]) {
            if ($from->year < 1) {
                continue;
            }
            $limit = $this->limit($from, $to);
            $history[] = [
                'period' => ['unit' => $period->unit, 'anchor' => $from->toDateString(), 'date_from' => $from->toDateString(), 'date_to' => $to->toDateString()],
                'limit_minor' => $limit?->value(),
                'actual_minor' => $this->spent($from, $to)?->value() ?? '0',
            ];
        }

        return $history;
    }

    public function report(ReportingPeriod $period, CarbonImmutable $today): array
    {
        $limit = $this->limit($period->dateFrom, $period->dateTo);
        if (! $this->planned && $limit === null && $this->spent($period->dateFrom, $period->dateTo) === null) {
            return ['overdue_minor' => '0', 'planned_minor' => '0', 'available_minor' => null, 'recurring_paid_minor' => '0', 'limit_minor' => null, 'actual_minor' => '0', 'remaining_minor' => null, 'daily' => []];
        }

        $planned = $paid = $spent = $pace = $zero = ExactInteger::from(0);
        $daily = [];
        for ($from = $period->dateFrom; $from <= $period->dateTo; $from = $from->startOfMonth()->addMonth()) {
            $base = $pace;
            $to = $from->endOfMonth()->min($period->dateTo);
            for ($day = $from; $day <= $to; $day = $day->addDay()) {
                $date = $day->toDateString();
                $planned = $planned->add($this->planned[$date] ?? $zero);
                $paid = $paid->add($this->recurringPaid[$date] ?? $zero);
                $spent = $spent->add($this->spending[$date] ?? $zero);
                $pace = $base->add($this->allowance($from, $day));
                $daily[] = [
                    'date' => $date,
                    'actual_minor' => $day > $today ? null : $spent->value(),
                    'planned_minor' => $planned->value(), 'pace_minor' => $pace->value(),
                ];
            }
        }

        return [
            'limit_minor' => $limit?->value(),
            'actual_minor' => $spent->value(),
            'available_minor' => $limit?->subtract($spent)->subtract($planned)->value(),
            'recurring_paid_minor' => $paid->value(),
            'overdue_minor' => $this->overdue?->value() ?? '0',
            'planned_minor' => $planned->value(),
            'remaining_minor' => $limit?->subtract($spent)->value(),
            'daily' => $daily,
        ];
    }
}
