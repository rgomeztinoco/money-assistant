<?php

namespace App\Actions\Budgets;

use App\Actions\Reporting\EquivalentPeriods;
use App\Actions\Reporting\ReportingPeriod;
use App\ExactInteger;
use Carbon\CarbonImmutable;

final class BudgetSeries
{
    /** @var array<string, list<ExactInteger>> */
    private array $limits = [];

    /** @var array<string, ExactInteger> */
    private array $spending = [];

    public function plan(string $month, int $amount): void
    {
        $this->limits[$month][] = ExactInteger::from($amount);
    }

    public function spend(string $date, ExactInteger $amount): void
    {
        $this->spending[$date] = ($this->spending[$date] ?? ExactInteger::from(0))->add($amount);
    }

    public function spent(CarbonImmutable $from, CarbonImmutable $to, bool $plannedOnly = false): ExactInteger
    {
        $start = $from->toDateString();
        $end = $to->toDateString();
        $total = ExactInteger::from(0);
        foreach ($this->spending as $date => $amount) {
            if ($date >= $start && $date <= $end && (! $plannedOnly || isset($this->limits[substr($date, 0, 7)]))) {
                $total = $total->add($amount);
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

    /** @return array<string, mixed> */
    public function report(ReportingPeriod $period, EquivalentPeriods $periods, CarbonImmutable $today): array
    {
        $history = [];
        foreach (array_reverse($periods->comparisons()) as [$from, $to]) {
            $limit = $this->limit($from, $to);
            $history[] = [
                'period' => ['unit' => $period->unit, 'anchor' => $from->toDateString(), 'date_from' => $from->toDateString(), 'date_to' => $to->toDateString()],
                'limit_minor' => $limit?->value(),
                'actual_minor' => $this->spent($from, $to, $limit !== null)->value(),
            ];
        }

        $limit = $this->limit($period->dateFrom, $period->dateTo);
        $spent = $pace = $zero = ExactInteger::from(0);
        $daily = [];
        for ($from = $period->dateFrom; $from <= $period->dateTo; $from = $from->startOfMonth()->addMonth()) {
            $planned = isset($this->limits[$from->format('Y-m')]);
            $base = $pace;
            $to = $from->endOfMonth()->min($period->dateTo);
            for ($day = $from; $day <= $to; $day = $day->addDay()) {
                $date = $day->toDateString();
                if ($limit === null || $planned) {
                    $spent = $spent->add($this->spending[$date] ?? $zero);
                }
                $pace = $base->add($this->allowance($from, $day));
                $daily[] = [
                    'date' => $date,
                    'actual_minor' => $day > $today ? null : $spent->value(),
                    'pace_minor' => $pace->value(),
                ];
            }
        }

        return [
            'limit_minor' => $limit?->value(),
            'actual_minor' => $spent->value(),
            'remaining_minor' => $limit?->subtract($spent)->value(),
            'daily' => $daily,
            'history' => $history,
        ];
    }
}
