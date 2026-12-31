<?php

namespace App\Actions\RecurringExpenses;

use App\Models\RecurringExpense;
use Carbon\CarbonImmutable;

final class Schedule
{
    public const MATCH_WINDOW_DAYS = 3;

    public static function anniversary(string $monthDay, int $year): CarbonImmutable
    {
        [$month,$day] = array_map('intval', explode('-', $monthDay));
        $date = CarbonImmutable::createMidnightDate($year, $month, 1);

        return $date->day(min($day, $date->daysInMonth));
    }

    public static function dates(RecurringExpense $plan, CarbonImmutable $through): \Generator
    {
        if (! $plan->first_due_on) {
            return;
        }
        $first = CarbonImmutable::parse($plan->first_due_on);
        for ($i = 0; ; $i++) {
            $day = match ($plan->frequency) {
                'weekly' => $first->addWeeks($i),
                'monthly' => $first->addMonthsNoOverflow($i),
                default => self::anniversary($plan->due_month_day ?? $first->format('m-d'), $first->year + $i),
            };
            if ($day > $through) {
                break;
            }
            yield $day->toDateString();
        }
    }
}
