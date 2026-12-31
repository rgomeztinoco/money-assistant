<?php

namespace App\Http\Controllers;

use App\Actions\RecurringExpenses\ReadOccurrences;
use App\Actions\RecurringExpenses\ReadRecurringPlan;
use App\Actions\RecurringExpenses\Schedule;
use App\Http\Requests\SaveYearlyPaymentRequest;
use App\Models\RecurringExpense;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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
            if ($payment->isDirty(['ends_on', 'occurrence_count']) && ($last = Schedule::lastDate($payment))) {
                $paid = collect($occurrences->handle($request->user(), CarbonImmutable::now(config('app.reporting_timezone'))))
                    ->where('plan_id', $payment->id)->whereNotNull('paid_on')->max('scheduled_on');
                if ($paid && $paid > $last->toDateString()) {
                    throw ValidationException::withMessages(['ends_on' => 'The plan must include all paid installments.']);
                }
            }
            if ($payment->debt_id) {
                if ($payment->isDirty(['currency', 'frequency', 'first_due_on'])) {
                    throw ValidationException::withMessages(['first_due_on' => 'Linked plans keep their original dates and currency. Reschedule individual installments instead.']);
                }
                $payment->category_id ??= $payment->debt->category_id;
                $payment->debt->update(['category_id' => $payment->category_id]);
                if ($payment->isDirty(['amount_minor', 'occurrence_count'])) {
                    $payment->final_amount_minor = null;
                }
            }
            if ($payment->isDirty(['name', 'amount_minor', 'merchant']) && ! $payment->isDirty(['frequency', 'first_due_on', 'currency'])) {
                $occurrences->preserveMatches($request->user(), $payment);
            }
            $payment->save();
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Recurring expense updated.']);

        return $this->redirectToWorkspace('yearly_payments.index');
    }
}
