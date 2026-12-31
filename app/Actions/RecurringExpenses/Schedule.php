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

    public static function lastDate(RecurringExpense $plan): ?CarbonImmutable
    {
        if ($plan->ends_on) {
            return CarbonImmutable::parse($plan->ends_on);
        }
        if (! $plan->occurrence_count || ! $plan->first_due_on) {
            return null;
        }
        $first = CarbonImmutable::parse($plan->first_due_on);
        $offset = $plan->occurrence_count - 1;

        return match ($plan->frequency) {
            'weekly' => $first->addWeeks($offset),
            'monthly' => $first->addMonthsNoOverflow($offset),
            default => self::anniversary($plan->due_month_day ?? $first->format('m-d'), $first->year + $offset),
        };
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
            if ($day > $through || ($plan->ends_on && $day->toDateString() > $plan->ends_on) || ($plan->occurrence_count && $i >= $plan->occurrence_count)) {
                break;
            }
            yield $day->toDateString();
        }
    }
}
