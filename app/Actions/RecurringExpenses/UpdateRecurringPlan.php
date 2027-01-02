<?php

namespace App\Actions\RecurringExpenses;

use App\Models\RecurringExpense;
use App\Models\RecurringExpenseOccurrence;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UpdateRecurringPlan
{
    public function __construct(
        private ReadOccurrences $occurrences,
        private MatchInstallments $installments,
    ) {}

    public function handle(User $owner, RecurringExpense $plan, array $attributes): void
    {
        DB::transaction(function () use ($owner, $plan, $attributes) {
            $payment = $this->lockedPlan($owner, $plan);
            $payment->fill($attributes);
            $scheduleChanged = $payment->isDirty(['frequency', 'first_due_on', 'due_month_day']);
            if ($payment->isDirty(['ends_on', 'occurrence_count']) && ($last = Schedule::lastDate($payment))) {
                $paid = collect($this->occurrences->handle($owner, CarbonImmutable::now(config('app.reporting_timezone'))))
                    ->where('plan_id', $payment->id)->whereNotNull('paid_on')->max('scheduled_on');
                if ($paid && $paid > $last->toDateString()) {
                    throw ValidationException::withMessages(['ends_on' => 'The plan must include all paid installments.']);
                }
            }
            if ($payment->debt_id) {
                if ($scheduleChanged || $payment->isDirty('currency')) {
                    throw ValidationException::withMessages(['first_due_on' => 'Linked plans keep their original dates and currency. Reschedule individual installments instead.']);
                }
                $payment->category_id ??= $payment->debt->category_id;
                $payment->debt->update(['category_id' => $payment->category_id]);
                if ($payment->isDirty(['amount_minor', 'occurrence_count'])) {
                    $payment->final_amount_minor = null;
                }
            } elseif ($scheduleChanged || $payment->isDirty(['name', 'amount_minor', 'merchant', 'currency'])) {
                $matches = $this->preserveMatches($owner, $payment);
                if ($scheduleChanged && ! $payment->isDirty('currency')) {
                    $this->alignMatches($payment, $matches);
                }
            }
            $payment->save();
        }, 3);
    }

    public function setActive(User $owner, RecurringExpense $yearlyPayment, bool $active): void
    {
        $today = CarbonImmutable::now(config('app.reporting_timezone'))->startOfDay();
        DB::transaction(function () use ($owner, $yearlyPayment, $active, $today) {
            $yearlyPayment = $this->lockedPlan($owner, $yearlyPayment);
            if ($active === $yearlyPayment->is_active) {
                return;
            }
            if (! $active && ! $yearlyPayment->debt_id) {
                $this->preserveMatches($owner, $yearlyPayment);
            }
            if ($active && $yearlyPayment->paused_on) {
                $paid = $yearlyPayment->debt_id
                    ? collect($this->occurrences->handle($owner, $today))->where('plan_id', $yearlyPayment->id)->whereNotNull('debt_id')->pluck('scheduled_on')->all()
                    : [];
                foreach (Schedule::dates($yearlyPayment, $today->subDay()) as $date) {
                    if ($date >= $yearlyPayment->paused_on && ! in_array($date, $paid, true)) {
                        RecurringExpenseOccurrence::query()->firstOrCreate(['recurring_expense_id' => $yearlyPayment->id, 'scheduled_on' => $date], ['skipped' => true]);
                    }
                }
            }
            $yearlyPayment->update(['is_active' => $active, 'paused_on' => $active ? null : ($yearlyPayment->paused_on ?? $today->toDateString())]);
        }, 3);
    }

    public function updateOccurrence(User $owner, RecurringExpense $plan, array $data): void
    {
        DB::transaction(function () use ($plan, $owner, $data) {
            $payment = $this->lockedPlan($owner, $plan);
            $action = $data['action'];
            if ($action === 'match') {
                $charge = Transaction::query()->whereBelongsTo($owner, 'owner')->whereKey($data['transaction_id'])->lockForUpdate()->firstOrFail();
            }
            $through = CarbonImmutable::now(config('app.reporting_timezone'))->addDays(90);
            $bills = $this->occurrences->handle($owner, $through, true);
            $bill = collect($bills)
                ->where('plan_id', $payment->id)
                ->firstWhere('scheduled_on', $data['scheduled_on']);

            if (! $bill) {
                throw ValidationException::withMessages(['action' => 'This bill or charge has changed. Refresh and try again.']);
            }
            if (isset($charge) && ($data['manual'] ?? false)) {
                $bill['candidates'] = $this->occurrences->manualMatches($payment, $bill, $bills, $charge->occurred_on->format('Y-m'));
            }
            $validMatch = $action === 'match' && in_array((int) $data['transaction_id'], array_column($bill['candidates'], 'id'), true);
            if (isset($bill['debt_id'])) {
                if ($action === 'undo' && $bill['payments']) {
                    $this->installments->undo($payment, $bill);

                    return;
                }
                if ($validMatch || ($action === 'confirm' && empty($data['transaction_id']))) {
                    $this->installments->pay($owner, $payment, $bill, $data);

                    return;
                }
                if (in_array($action, ['confirm', 'match', 'undo'], true)) {
                    throw ValidationException::withMessages(['action' => 'Choose a valid installment payment.']);
                }
                if ($action === 'skip' && $bill['payments']) {
                    throw ValidationException::withMessages(['action' => 'Undo the payment before skipping this installment.']);
                }
                if ($action === 'reschedule' && $data['rescheduled_to'] < $payment->debt->opened_on->toDateString()) {
                    throw ValidationException::withMessages(['rescheduled_to' => 'Choose a date on or after opening.']);
                }
            }
            if ($action === 'confirm'
                || ($action === 'match' && ! $validMatch)
                || ($action === 'undo') !== ($bill['status'] === 'paid')
            ) {
                throw ValidationException::withMessages(['action' => 'This bill or charge has changed. Refresh and try again.']);
            }
            RecurringExpenseOccurrence::query()->updateOrCreate(['recurring_expense_id' => $payment->id, 'scheduled_on' => $bill['scheduled_on']], [
                ...(isset($data['amount_minor']) && $action === 'reschedule' ? ['amount_minor' => $data['amount_minor']] : []),
                'transaction_id' => $action === 'match' ? $data['transaction_id'] : null,
                'skipped' => $action === 'skip',
                'manual_only' => $action === 'undo',
                'rescheduled_to' => $action === 'reschedule' ? $data['rescheduled_to'] : $bill['due_on'],
            ]);
        }, 3);
    }

    private function lockedPlan(User $owner, RecurringExpense $plan): RecurringExpense
    {
        return RecurringExpense::query()
            ->whereBelongsTo($owner, 'owner')
            ->whereKey($plan->id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function preserveMatches(User $owner, RecurringExpense $payment): array
    {
        $matches = [];
        $today = CarbonImmutable::now(config('app.reporting_timezone'));
        foreach ($this->occurrences->handle($owner, $today) as $bill) {
            if ($bill['plan_id'] !== $payment->id) {
                continue;
            }
            if (! $bill['transaction_id']) {
                if ($bill['status'] === 'overdue' && $payment->isDirty('amount_minor') && ! $payment->isDirty(['frequency', 'first_due_on', 'due_month_day', 'currency'])) {
                    RecurringExpenseOccurrence::query()->updateOrCreate([
                        'recurring_expense_id' => $payment->id,
                        'scheduled_on' => $bill['scheduled_on'],
                    ], ['amount_minor' => $bill['amount_minor']]);
                }

                continue;
            }

            $match = RecurringExpenseOccurrence::query()->updateOrCreate([
                'recurring_expense_id' => $payment->id,
                'scheduled_on' => $bill['scheduled_on'],
            ], ['transaction_id' => $bill['transaction_id'], 'amount_minor' => $bill['amount_minor']]);

            if ($bill['currency'] === $payment->currency->value) {
                $matches[$bill['scheduled_on']] = $match;
            }
        }

        return $matches;
    }

    private function alignMatches(RecurringExpense $plan, array $matches): void
    {
        if ($matches === []) {
            return;
        }

        $decisions = RecurringExpenseOccurrence::query()
            ->where('recurring_expense_id', $plan->id)
            ->pluck('scheduled_on')->flip();
        $window = Schedule::MATCH_WINDOW_DAYS;
        $end = CarbonImmutable::parse(max(array_keys($matches)))->addDays($window);
        foreach (Schedule::dates($plan, $end) as $date) {
            if ($decisions->has($date)) {
                continue;
            }

            $day = CarbonImmutable::parse($date);
            $nearby = [];
            foreach (range(-$window, $window) as $offset) {
                $match = $matches[$day->addDays($offset)->toDateString()] ?? null;
                if ($match !== null) {
                    $nearby[] = $match;
                }
            }
            if (count($nearby) === 1) {
                $match = $nearby[0];
                if ($match->rescheduled_to === $match->scheduled_on) {
                    $match->rescheduled_to = null;
                }
                $match->scheduled_on = $date;
                $match->save();
            }
        }
    }
}
