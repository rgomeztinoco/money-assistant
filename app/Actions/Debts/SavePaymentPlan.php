<?php

namespace App\Actions\Debts;

use App\Actions\RecurringExpenses\MatchInstallments;
use App\Actions\RecurringExpenses\ReadOccurrences;
use App\DebtDirection;
use App\DebtEntryKind;
use App\Models\Category;
use App\Models\Debt;
use App\Models\RecurringExpense;
use App\Models\Transaction;
use App\Models\User;
use App\TransactionKind;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class SavePaymentPlan
{
    public function handle(User $owner, Debt $debt, array $data): void
    {
        $mode = $data['plan_mode'] ?? 'keep';
        $plan = $debt->plan()->lockForUpdate()->first();
        if ($plan && ! in_array($mode, ['keep', 'unlink'])) {
            throw ValidationException::withMessages(['plan_mode' => 'Edit the existing schedule or unlink it first.']);
        }
        if ($mode === 'link') {
            $plan = RecurringExpense::query()->whereBelongsTo($owner, 'owner')->whereNull('debt_id')->where('currency', $debt->currency)->whereNotNull('first_due_on')->lockForUpdate()->find((int) $data['plan_id']);
            if (! $plan || $plan->first_due_on < $debt->opened_on->toDateString()) {
                throw ValidationException::withMessages(['plan_id' => 'Choose an unlinked plan in this currency starting on or after the opening date.']);
            }
        }
        if ($mode === 'unlink') {
            if ($debt->purchase_id || $debt->entries()->whereNotNull('installments')->exists()) {
                throw ValidationException::withMessages(['plan_mode' => 'Undo any installment allocations before unlinking a financed plan.']);
            }
            $plan?->update(['debt_id' => null]);

            return;
        }
        $incoming = $debt->direction === DebtDirection::Receivable;
        $category = $data['category_id'] ?? $plan->category_id ?? $debt->category_id;
        if (! $incoming && ! $category) {
            $category = Category::query()->whereBelongsTo($owner, 'owner')->whereNull('parent_id')->whereNull('archived_at')
                ->whereRaw("lower(name) = 'debt payments'")->firstOrCreate(['user_id' => $owner->id], ['name' => 'Debt payments'])->id;
        }
        if (! empty($data['purchase_id'])) {
            $purchase = Transaction::query()->whereBelongsTo($owner, 'owner')->where('kind', TransactionKind::Spending)->where('currency', $debt->currency)->whereNull('voided_at')->whereDoesntHave('debtEntry')->lockForUpdate()->findOrFail((int) $data['purchase_id']);
            if ($incoming || $debt->repayment_mode !== 'financed' || $purchase->amount_minor > $debt->opening_balance_minor || Debt::where('purchase_id', $purchase->id)->whereKeyNot($debt->id)->exists() || ! in_array($mode, ['count', 'date', 'fixed'])) {
                throw ValidationException::withMessages(['purchase_id' => 'Choose an unfinanced purchase and a repayment plan covering its full amount.']);
            }
            $debt->setAttribute('purchase_id', $purchase->id);
        }
        $debt->category_id = $incoming ? null : $category;
        $debt->save();
        if (in_array($mode, ['count', 'date', 'fixed'])) {
            $balance = (int) $debt->balance()->value();
            $start = CarbonImmutable::parse($data['first_due_on']);
            if ($balance <= 0) {
                throw ValidationException::withMessages(['opening_balance_minor' => 'A payment plan needs an outstanding balance.']);
            }
            if ($mode === 'fixed') {
                $amount = (int) $data['payment_minor'];
                $count = intdiv($balance - 1, $amount) + 1;
            } else {
                $count = (int) ($data['installment_count'] ?? 0);
                if ($mode === 'date') {
                    $end = CarbonImmutable::parse($data['payoff_on']);
                    $months = ($end->year - $start->year) * 12 + $end->month - $start->month;
                    $count = $months + ($start->addMonthsNoOverflow($months)->lte($end) ? 1 : 0);
                }
                if ($count < 1 || $count > $balance) {
                    throw ValidationException::withMessages(['plan_mode' => 'Choose at least one minor unit per installment.']);
                }
                $amount = intdiv($balance, $count);
            }
            if ($count > 1200) {
                throw ValidationException::withMessages(['plan_mode' => 'Choose a schedule with at most 1,200 installments.']);
            }
            $plan = new RecurringExpense(['user_id' => $owner->id, 'currency' => $debt->currency, 'name' => $debt->name, 'merchant' => $data['merchant'] ?? $debt->counterparty, 'frequency' => 'monthly', 'first_due_on' => $data['first_due_on'], 'amount_minor' => min($amount, $balance), 'occurrence_count' => $count, 'final_amount_minor' => $balance - ($count - 1) * $amount, 'cushion_minor' => 0, 'is_active' => true]);
        }
        if (! $plan) {
            return;
        }
        $plan->fill(['category_id' => $debt->category_id, 'debt_id' => $debt->id, 'plan_type' => $data['plan_type'] ?? $plan->plan_type ?? 'obligation', 'payment_method' => $data['payment_method'] ?? $plan->payment_method ?? 'direct', 'card_label' => $data['card_label'] ?? $plan->card_label]);
        if ($plan->payment_method === 'card' && ($debt->repayment_mode !== 'financed' || $incoming)) {
            throw ValidationException::withMessages(['payment_method' => 'Card settlement requires an already recorded purchase.']);
        }
        if ($mode === 'link' && ! $plan->ends_on && ! $plan->occurrence_count) {
            $total = (int) $debt->balance()->value();
            foreach ($debt->entries as $entry) {
                if ($entry->kind === DebtEntryKind::Repayment && ! $entry->isVoided() && $entry->occurred_on->toDateString() >= $plan->first_due_on) {
                    $total += $entry->amount_minor;
                }
            }
            if ($total > 0) {
                $count = intdiv($total - 1, $plan->amount_minor) + 1;
                if ($count > 1200) {
                    throw ValidationException::withMessages(['plan_id' => 'Choose a plan with at most 1,200 installments.']);
                }
                $plan->occurrence_count = $count;
                $plan->final_amount_minor = $total - ($count - 1) * $plan->amount_minor;
            }
        }
        $previousMatches = [];
        if ($mode === 'link' && $debt->spendsRepayments() && $plan->payment_method === 'direct') {
            $previousMatches = collect(app(ReadOccurrences::class)->handle($owner, CarbonImmutable::now(config('app.reporting_timezone'))->addDays(3)))
                ->where('plan_id', $plan->id)->whereNotNull('transaction_id')->pluck('transaction_id')->all();
        }
        $plan->save();
        if ($previousMatches) {
            app(MatchInstallments::class)->automatic($owner, $previousMatches);
        }
        $debt->update(['monthly_target_minor' => null]);
    }
}
