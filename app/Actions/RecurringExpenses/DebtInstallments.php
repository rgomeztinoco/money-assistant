<?php

namespace App\Actions\RecurringExpenses;

use App\DebtDirection;
use App\DebtEntryKind;
use App\Models\RecurringExpense;
use App\Models\RecurringExpenseOccurrence;
use Carbon\CarbonImmutable;

final class DebtInstallments
{
    public function rows(RecurringExpense $plan, CarbonImmutable $through, bool $uncapped = false): array
    {
        $debt = $plan->debt;
        $today = now(config('app.reporting_timezone'))->toDateString();
        $changes = RecurringExpenseOccurrence::where('recurring_expense_id', $plan->id)->get()->keyBy('scheduled_on');
        $lastAllocated = $debt->entries->flatMap(fn ($entry) => array_keys($entry->installments ?? []))->max();
        $end = max($through->toDateString(), $changes->keys()->max() ?? '', $lastAllocated ?? '', $today);
        $rows = [];
        foreach (Schedule::dates($plan, CarbonImmutable::parse($end)) as $index => $date) {
            $change = $changes->get($date);
            if ($change?->skipped) {
                continue;
            }
            $amount = $change->amount_minor ?? (($index + 1 === $plan->occurrence_count ? $plan->final_amount_minor : null) ?? $plan->amount_minor);
            $rows[$date] = ['plan_id' => $plan->id, 'debt_id' => $debt->id, 'payment_method' => $plan->payment_method, 'incoming' => $debt->direction === DebtDirection::Receivable,
                'name' => $plan->name, 'currency' => $plan->currency->value, 'category_id' => $plan->category_id, 'installment' => $index + 1, 'count' => $plan->occurrence_count,
                'scheduled_on' => $date, 'due_on' => $change->rescheduled_to ?? $date, 'amount_minor' => (string) $amount, 'paid_minor' => null, 'paid_on' => null, 'payments' => [], 'transaction_id' => null, 'candidates' => [], 'manual_only' => $change->manual_only ?? false];
        }
        $balance = $debt->balance()->value();
        $rows = collect($rows)->sortBy('due_on')->all();
        foreach ($debt->entries->sortBy('occurred_on') as $entry) {
            if ($entry->kind !== DebtEntryKind::Repayment || $entry->isVoided()) {
                continue;
            }
            $paidOn = $entry->occurred_on->toDateString();
            $allocations = $entry->installments;
            if ($allocations === null) {
                $matching = collect($rows)->filter(fn ($r) => ! $r['manual_only'] && ($r['due_on'] === $paidOn || ($plan->frequency === 'monthly' && substr($r['due_on'], 0, 7) === substr($paidOn, 0, 7)) || abs($entry->occurred_on->diffInDays($r['due_on'])) <= 3));
                $exact = $matching->where('due_on', $paidOn);
                $date = $changes->first(fn ($c) => $entry->transaction_id && $c->transaction_id === $entry->transaction_id)->scheduled_on
                    ?? ($exact->count() === 1 ? $exact->keys()->first() : ($matching->count() === 1 ? $matching->keys()->first() : null));
                $allocations = $date ? [$date => $entry->amount_minor] : [];
            }
            foreach ($allocations as $date => $amount) {
                if (! isset($rows[$date])) {
                    continue;
                }
                $rows[$date]['payments'][] = ['entry_id' => $entry->id, 'category_id' => $debt->spendsRepayments() ? ($entry->transaction->category_id ?? $plan->category_id) : $plan->category_id, 'transaction_id' => $entry->transaction_id, 'amount_minor' => (string) $amount, 'date' => $paidOn, 'indirect' => ! $debt->spendsRepayments() || ! $entry->transaction_id];
                $rows[$date]['paid_minor'] = bcadd($rows[$date]['paid_minor'] ?? '0', (string) (int) $amount);
                $rows[$date]['paid_on'] = $paidOn;
                $rows[$date]['transaction_id'] = $entry->transaction_id;
            }
        }
        $result = [];
        foreach ($rows as $row) {
            $remaining = max(0, (int) $row['amount_minor'] - (int) $row['paid_minor']);
            $missed = $plan->plan_type === 'goal' && substr($row['due_on'], 0, 7) < substr($today, 0, 7) && $remaining > 0;
            $outstanding = $missed || ! $plan->is_active ? 0 : ($uncapped ? $remaining : min($remaining, (int) $balance));
            $balance = bcsub($balance, (string) $outstanding);
            $row['outstanding_minor'] = (string) $outstanding;
            $row['status'] = $missed ? 'missed' : ($outstanding === 0 ? 'paid' : ($row['paid_minor'] ? 'partial' : ($row['due_on'] < $today ? 'overdue' : 'planned')));
            if (! $row['payments'] && ((! $outstanding && ! $missed) || $row['due_on'] > $through->toDateString() || ! $plan->is_active)) {
                continue;
            }
            $result[] = $row;
        }

        return $result;
    }
}
