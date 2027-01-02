<?php

namespace App\Actions\Budgets;

use App\Actions\Reporting\ReportingPeriod;
use App\Currency;
use Carbon\CarbonImmutable;

final class BudgetCommitments
{
    public static function items(array $bills, Currency $currency, ReportingPeriod $period, CarbonImmutable $today): \Generator
    {
        foreach ($bills as $bill) {
            if ($bill['currency'] !== $currency->value || ($bill['incoming'] ?? false)) {
                continue;
            }
            $details = [
                'name' => $bill['name'], 'plan_id' => $bill['plan_id'], 'category_id' => $bill['category_id'],
                'due_on' => $bill['due_on'], 'scheduled_on' => $bill['scheduled_on'],
                'installment' => $bill['installment'] ?? null, 'count' => $bill['count'] ?? null,
                'debt_id' => $bill['debt_id'] ?? null,
            ];
            $payments = $bill['payments'] ?? ($bill['transaction_id'] ? [['transaction_id' => $bill['transaction_id'], 'amount_minor' => $bill['paid_minor'], 'date' => $bill['paid_on']]] : []);
            $expected = (int) $bill['amount_minor'];
            foreach ($payments as $payment) {
                $part = isset($bill['debt_id']) ? min($expected, (int) $payment['amount_minor']) : $expected;
                yield [...$details, ...$payment, 'status' => 'paid', 'expected_minor' => (string) $part,
                    'budget_date' => $bill['due_on']];
                $expected -= $part;
            }
            $open = $bill['outstanding_minor'] ?? ($bill['transaction_id'] ? '0' : $bill['amount_minor']);
            if ($open === '0' || $bill['status'] === 'missed') {
                continue;
            }
            $day = CarbonImmutable::parse($bill['due_on']);
            $overdue = $day < $today && $today->between($period->dateFrom, $period->dateTo);
            if ($overdue && $day < $period->dateFrom) {
                $day = $today;
            }
            yield [...$details, 'date' => $day->toDateString(), 'amount_minor' => $open, 'expected_minor' => $open, 'budget_date' => $bill['due_on'], 'status' => $overdue ? 'overdue' : 'reserved', 'transaction_id' => null];
        }
    }
}
