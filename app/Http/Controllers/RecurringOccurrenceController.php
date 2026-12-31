<?php

namespace App\Http\Controllers;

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
            'action' => ['required', 'in:skip,reschedule,match,undo'],
            'transaction_id' => ['required_if:action,match', 'nullable', 'integer'],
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
            if (! $bill || ($action === 'undo') !== ($bill['status'] === 'paid') || ($action === 'match' && ! in_array((int) $data['transaction_id'], array_column($bill['candidates'], 'id'), true))) {
                throw ValidationException::withMessages(['action' => 'This bill or charge has changed. Refresh and try again.']);
            }
            RecurringExpenseOccurrence::query()->updateOrCreate(['recurring_expense_id' => $payment->id, 'scheduled_on' => $bill['scheduled_on']], [
                'transaction_id' => $action === 'match' ? $data['transaction_id'] : null,
                'skipped' => $action === 'skip',
                'manual_only' => $action === 'undo',
                'rescheduled_to' => $action === 'reschedule' ? $data['rescheduled_to'] : $bill['due_on'],
            ]);
        });

        return to_route('yearly_payments.index');
    }
}
