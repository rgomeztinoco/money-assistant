<?php

namespace App\Http\Controllers;

use App\Actions\RecurringExpenses\ReadOccurrences;
use App\Actions\RecurringExpenses\ReadRecurringPlan;
use App\Http\Requests\SaveYearlyPaymentRequest;
use App\Models\RecurringExpense;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class YearlyPaymentController extends Controller
{
    public function index(Request $request, ReadRecurringPlan $plan): Response
    {
        return Inertia::render('yearly-payments/index', $plan->handle($request->user()));
    }

    public function store(SaveYearlyPaymentRequest $request): RedirectResponse
    {
        RecurringExpense::query()->create(['user_id' => $request->user()->getKey(), ...$request->paymentAttributes()]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Recurring expense added.']);

        return $this->redirectToWorkspace('yearly_payments.index');
    }

    public function update(SaveYearlyPaymentRequest $request, RecurringExpense $yearlyPayment, ReadOccurrences $occurrences): RedirectResponse
    {
        DB::transaction(function () use ($request, $yearlyPayment, $occurrences) {
            $payment = RecurringExpense::query()->whereKey($yearlyPayment->id)->lockForUpdate()->firstOrFail();
            $payment->fill($request->paymentAttributes());
            if ($payment->isDirty(['name', 'amount_minor', 'merchant']) && ! $payment->isDirty(['frequency', 'first_due_on', 'currency'])) {
                $occurrences->preserveMatches($request->user(), $payment);
            }
            $payment->save();
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Recurring expense updated.']);

        return $this->redirectToWorkspace('yearly_payments.index');
    }
}
