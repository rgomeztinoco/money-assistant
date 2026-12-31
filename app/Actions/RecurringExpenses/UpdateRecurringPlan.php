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
    public function __construct(private ReadOccurrences $occurrences) {}

    public function handle(User $owner, RecurringExpense $plan, array $attributes): void
    {
        DB::transaction(function () use ($owner, $plan, $attributes) {
            $payment = $this->lockedPlan($owner, $plan);
            $payment->fill($attributes);
            $scheduleChanged = $payment->isDirty(['frequency', 'first_due_on', 'due_month_day']);
            if ($scheduleChanged || $payment->isDirty(['name', 'amount_minor', 'merchant', 'currency'])) {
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
            if (! $active) {
                $this->preserveMatches($owner, $yearlyPayment);
            }
            if ($active && $yearlyPayment->paused_on) {
                foreach (Schedule::dates($yearlyPayment, $today->subDay()) as $date) {
                    if ($date >= $yearlyPayment->paused_on) {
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
                Transaction::query()->whereBelongsTo($owner, 'owner')->whereKey($data['transaction_id'])->lockForUpdate()->firstOrFail();
            }
            $through = CarbonImmutable::now(config('app.reporting_timezone'))->addDays(90);
            $bill = collect($this->occurrences->handle($owner, $through, true))
                ->where('plan_id', $payment->id)
                ->firstWhere('scheduled_on', $data['scheduled_on']);

            if (! $bill
                || ($action === 'undo') !== ($bill['status'] === 'paid')
                || ($action === 'match' && ! in_array((int) $data['transaction_id'], array_column($bill['candidates'], 'id'), true))
            ) {
                throw ValidationException::withMessages(['action' => 'This bill or charge has changed. Refresh and try again.']);
            }
            RecurringExpenseOccurrence::query()->updateOrCreate(['recurring_expense_id' => $payment->id, 'scheduled_on' => $bill['scheduled_on']], [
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
            if ($bill['plan_id'] !== $payment->id || ! $bill['transaction_id']) {
                continue;
            }

            $match = RecurringExpenseOccurrence::query()->updateOrCreate([
                'recurring_expense_id' => $payment->id,
                'scheduled_on' => $bill['scheduled_on'],
            ], ['transaction_id' => $bill['transaction_id']]);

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
