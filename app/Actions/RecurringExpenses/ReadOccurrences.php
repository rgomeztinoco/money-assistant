<?php

namespace App\Actions\RecurringExpenses;

use App\MerchantNormalizer;
use App\Models\Debt;
use App\Models\RecurringExpense;
use App\Models\RecurringExpenseOccurrence;
use App\Models\Transaction;
use App\Models\User;
use App\TransactionKind;
use Carbon\CarbonImmutable;

final class ReadOccurrences
{
    public function __construct(private MerchantNormalizer $normalizer, private DebtInstallments $installments, private MatchInstallments $matcher) {}

    public function handle(User $owner, CarbonImmutable $through, bool $withChoices = false): array
    {
        $plans = RecurringExpense::query()->whereBelongsTo($owner, 'owner')
            ->with(['debt.entries.transaction', 'debt.entries.cardPayment'])->get();
        if ($plans->isEmpty()) {
            return [];
        }
        $today = now(config('app.reporting_timezone'))->toDateString();
        $decisions = RecurringExpenseOccurrence::query()->whereIn('recurring_expense_id', $plans->modelKeys())->get()->groupBy('recurring_expense_id');
        $lookahead = $through->addDays(2 * Schedule::MATCH_WINDOW_DAYS)->toDateString();
        $bills = [];
        $debtBills = [];
        $includeCandidates = $withChoices || $plans->contains('debt_id', null);
        foreach ($plans as $plan) {
            $changes = $decisions->get($plan->id, collect())->keyBy('scheduled_on');
            $history = $changes->whereNotNull('transaction_id')->keys()->all();
            if ($plan->debt_id) {
                $rows = $this->installments->rows($plan, $through);
                array_push($debtBills, ...($includeCandidates ? $this->matcher->candidates($plan, $rows) : $rows));
                if ($history === []) {
                    continue;
                }
            }

            $end = max($lookahead, $changes->max('scheduled_on') ?? '');
            $scheduled = array_fill_keys(iterator_to_array(Schedule::dates($plan, CarbonImmutable::parse($end))), true);
            $past = array_diff_key(array_fill_keys($history, false), $scheduled);
            $dates = $plan->debt_id ? $past : $scheduled + $past;
            foreach ($dates as $date => $onSchedule) {
                $change = $changes->get($date);
                $due = $change->rescheduled_to ?? $date;
                $active = $onSchedule && $plan->is_active;
                if ($change?->skipped || (! $change?->transaction_id && (! $active || $due > $lookahead))) {
                    continue;
                }
                $bills[] = [
                    'active' => $active, 'plan_id' => $plan->id, 'name' => $plan->name, 'merchant' => $plan->merchant ?? $plan->name,
                    'currency' => $plan->currency->value, 'amount_minor' => (string) ($change->amount_minor ?? $plan->amount_minor),
                    'category_id' => $plan->category_id, 'scheduled_on' => $date, 'due_on' => $due,
                    'transaction_id' => $change?->transaction_id, 'manual_only' => $change->manual_only ?? false,
                ];
            }
        }
        if (! $bills) {
            return collect($debtBills)->sortBy('due_on')->values()->all();
        }
        $charges = Transaction::query()->whereBelongsTo($owner, 'owner')->where('kind', TransactionKind::Spending)->whereDoesntHave('debtEntry.debt.plan')
            ->whereNotIn('id', Debt::whereBelongsTo($owner, 'owner')->whereNotNull('purchase_id')->select('purchase_id'))
            ->whereNull('voided_at')->where('occurred_on', '<=', $today)
            ->where(function ($q) use ($bills) {
                $q->where('occurred_on', '>=', CarbonImmutable::parse(min(array_column($bills, 'due_on')))->subDays(Schedule::MATCH_WINDOW_DAYS)->toDateString())
                    ->orWhereIn('id', array_filter(array_column($bills, 'transaction_id')));
            })->orderByDesc('occurred_on')->get(['id', 'description', 'currency', 'amount_minor', 'occurred_on', 'recurring_expense_id'])->keyBy('id');
        $reserved = RecurringExpenseOccurrence::query()->whereIn('transaction_id', $charges->modelKeys())->pluck('transaction_id')->flip();
        $byMerchant = [];
        foreach ($charges as $charge) {
            $key = $this->normalizer->normalizeOrNull($charge->description);
            if ($key !== null && ! $reserved->has($charge->id)) {
                $byMerchant[$key][] = $charge;
            }
        }
        $claims = $choices = [];
        foreach ($debtBills as $index => $debtBill) {
            foreach ($debtBill['candidates'] as $candidate) {
                $claims[$candidate['id']] = ($claims[$candidate['id']] ?? 0) + 1;
            }
            if (! $withChoices) {
                $debtBills[$index]['candidates'] = [];
            }
        }
        foreach ($bills as $i => $bill) {
            $due = CarbonImmutable::parse($bill['due_on']);
            if (! $bill['active'] || $charges->has($bill['transaction_id'])) {
                continue;
            }
            $key = $this->normalizer->normalizeOrNull($bill['merchant']);
            foreach ($byMerchant[$key] ?? [] as $charge) {
                if ($charge->currency->value !== $bill['currency'] || ($charge->recurring_expense_id && $charge->recurring_expense_id !== $bill['plan_id']) || $due->diffInDays($charge->occurred_on, absolute: true) > Schedule::MATCH_WINDOW_DAYS) {
                    continue;
                }
                $claims[$charge->id] = ($claims[$charge->id] ?? 0) + 1;
                $choices[$i][] = $charge->id;
            }
        }
        $result = $debtBills;
        foreach ($bills as $i => $bill) {
            $ids = $choices[$i] ?? [];
            $id = $bill['transaction_id'];
            if ($id && ! $charges->has($id)) {
                $id = null;
            }
            if (! $id && ! $bill['manual_only'] && count($ids) === 1 && $claims[$ids[0]] === 1 && (string) $charges[$ids[0]]->amount_minor === $bill['amount_minor']) {
                $id = $ids[0];
            }
            $paid = $id ? $charges->get($id) : null;
            if ((! $bill['active'] || $bill['due_on'] > $through->toDateString()) && ! $paid) {
                continue;
            }
            $bill['transaction_id'] = $paid?->id;
            $bill['currency'] = $paid?->currency->value ?? $bill['currency'];
            $bill['paid_on'] = $paid?->occurred_on->toDateString();
            $bill['paid_minor'] = $paid ? (string) $paid->amount_minor : null;
            $bill['status'] = $paid ? 'paid' : ($bill['due_on'] < $today ? 'overdue' : 'planned');
            $bill['candidates'] = $withChoices && ! $paid ? array_map(fn ($candidate) => [
                'id' => $candidate, 'amount_minor' => (string) $charges[$candidate]->amount_minor,
                'date' => $charges[$candidate]->occurred_on->toDateString(), 'description' => $charges[$candidate]->description,
            ], $ids) : [];
            unset($bill['active'],$bill['manual_only'], $bill['merchant']);
            $result[] = $bill;
        }

        return collect($result)->sortBy('due_on')->values()->all();
    }
}
