<?php

namespace App\Http\Controllers;

use App\Actions\RecurringExpenses\MatchInstallments;
use App\Actions\RecurringExpenses\ReadOccurrences;
use App\Models\RecurringExpense;
use App\Models\RecurringExpenseOccurrence;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RecurringOccurrenceController extends Controller
{
    public function __invoke(Request $request, RecurringExpense $yearlyPayment, ReadOccurrences $occurrences): RedirectResponse
    {
        abort_unless($yearlyPayment->user_id === $request->user()->getKey(), 403);
        $data = $request->validate([
            'scheduled_on' => ['required', 'date_format:Y-m-d'],
            'action' => ['required', 'in:skip,reschedule,match,undo,confirm'],
            'transaction_id' => ['required_if:action,match', 'nullable', 'integer'],
            'interest_minor' => ['nullable', 'integer', 'min:0', 'max:'.PHP_INT_MAX],
            'paid_minor' => ['nullable', 'integer', 'min:1'],
            'paid_on' => ['nullable', 'date_format:Y-m-d'],
            'amount_minor' => ['nullable', 'integer', 'min:1'],
            'cover_next' => ['sometimes', 'boolean'],
            'rescheduled_to' => ['required_if:action,reschedule', 'nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
        ]);
        DB::transaction(function () use ($yearlyPayment, $request, $data, $occurrences) {
            $payment = RecurringExpense::query()->whereKey($yearlyPayment->id)->lockForUpdate()->firstOrFail();
            $action = $data['action'];
            if ($action === 'match') {
                Transaction::query()->whereBelongsTo($request->user(), 'owner')->whereKey($data['transaction_id'])->lockForUpdate()->firstOrFail();
            }
            $through = CarbonImmutable::now(config('app.reporting_timezone'))->addDays(90);
            $bill = collect($occurrences->handle($request->user(), $through, true))->where('plan_id', $payment->id)->firstWhere('scheduled_on', $data['scheduled_on']);
            if ($bill && $payment->debt_id && in_array($action, ['confirm', 'match', 'undo'])) {
                $matcher = app(MatchInstallments::class);
                if ($action === 'undo' && $bill['payments']) {
                    $matcher->undo($payment, $bill);

                    return;
                }
                if ($action === 'confirm' && empty($data['transaction_id']) || ($action === 'match' && in_array((int) $data['transaction_id'], array_column($bill['candidates'], 'id'), true))) {
                    $matcher->pay($request->user(), $payment, $bill, $data);

                    return;
                }
                throw ValidationException::withMessages(['action' => 'Choose a valid installment payment.']);
            }
            if ($bill && $payment->debt_id && $action === 'skip' && $bill['payments']) {
                throw ValidationException::withMessages(['action' => 'Undo the payment before skipping this installment.']);
            }
            if ($payment->debt_id && $action === 'reschedule' && $data['rescheduled_to'] < $payment->debt->opened_on->toDateString()) {
                throw ValidationException::withMessages(['rescheduled_to' => 'Choose a date on or after opening.']);
            }
            if ($action === 'confirm' || ! $bill || ($action === 'undo') !== ($bill['status'] === 'paid') || ($action === 'match' && ! in_array((int) $data['transaction_id'], array_column($bill['candidates'], 'id'), true))) {
                throw ValidationException::withMessages(['action' => 'This bill or charge has changed. Refresh and try again.']);
            }
            RecurringExpenseOccurrence::query()->updateOrCreate(['recurring_expense_id' => $payment->id, 'scheduled_on' => $bill['scheduled_on']], [
                ...(isset($data['amount_minor']) && $action === 'reschedule' ? ['amount_minor' => $data['amount_minor']] : []),
                'transaction_id' => $action === 'match' ? $data['transaction_id'] : null,
                'skipped' => $action === 'skip',
                'manual_only' => $action === 'undo',
                'rescheduled_to' => $action === 'reschedule' ? $data['rescheduled_to'] : $bill['due_on'],
            ]);
        });

        return to_route('yearly_payments.index');
    }
}
