<?php

namespace App\Http\Controllers;

use App\Actions\RecurringExpenses\UpdateRecurringPlan;
use App\Models\RecurringExpense;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class RecurringOccurrenceController extends Controller
{
    public function __invoke(Request $request, RecurringExpense $yearlyPayment, UpdateRecurringPlan $updatePlan): RedirectResponse
    {
        abort_unless($yearlyPayment->user_id === $request->user()->getKey(), 403);
        $data = $request->validate([
            'scheduled_on' => ['required', 'date_format:Y-m-d'],
            'action' => ['required', 'in:skip,reschedule,match,undo,confirm'],
            'manual' => ['sometimes', 'boolean'],
            'transaction_id' => ['required_if:action,match', 'nullable', 'integer'],
            'interest_minor' => ['nullable', 'integer', 'min:0', 'max:'.PHP_INT_MAX],
            'paid_minor' => ['nullable', 'integer', 'min:1'],
            'paid_on' => ['nullable', 'date_format:Y-m-d'],
            'amount_minor' => ['nullable', 'integer', 'min:1'],
            'cover_next' => ['sometimes', 'boolean'],
            'rescheduled_to' => ['required_if:action,reschedule', 'nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
        ]);
        $updatePlan->updateOccurrence($request->user(), $yearlyPayment, $data);

        return to_route('yearly_payments.index');
    }
}
