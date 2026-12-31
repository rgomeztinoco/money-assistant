<?php

namespace App\Http\Controllers;

use App\Actions\RecurringExpenses\UpdateRecurringPlan;
use App\Http\Requests\ChangeYearlyPaymentStateRequest;
use App\Models\RecurringExpense;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

class YearlyPaymentStateController extends Controller
{
    public function update(ChangeYearlyPaymentStateRequest $request, RecurringExpense $yearlyPayment, UpdateRecurringPlan $updatePlan): RedirectResponse
    {
        $active = $request->boolean('is_active');
        $updatePlan->setActive($request->user(), $yearlyPayment, $active);
        Inertia::flash('toast', ['type' => 'success', 'message' => $active ? 'Recurring expense resumed.' : 'Recurring expense paused.']);

        return to_route('yearly_payments.index');
    }
}
