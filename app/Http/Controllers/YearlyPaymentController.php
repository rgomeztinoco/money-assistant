<?php

namespace App\Http\Controllers;

use App\Actions\RecurringExpenses\ReadOccurrences;
use App\Actions\RecurringExpenses\ReadRecurringPlan;
use App\Actions\RecurringExpenses\UpdateRecurringPlan;
use App\Http\Requests\SaveYearlyPaymentRequest;
use App\Models\RecurringExpense;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class YearlyPaymentController extends Controller
{
    public function legacy(Request $request): RedirectResponse
    {
        return to_route('yearly_payments.index', $request->query(), 301);
    }

    public function index(Request $request, ReadRecurringPlan $plan): Response
    {
        return Inertia::render('yearly-payments/index', $plan->handle($request->user()));
    }

    public function matches(Request $request, RecurringExpense $yearlyPayment, ReadOccurrences $occurrences): array
    {
        abort_unless($yearlyPayment->user_id === $request->user()->getKey(), 403);
        $data = $request->validate(['scheduled_on' => ['required', 'date_format:Y-m-d'], 'month' => ['required', 'date_format:Y-m']]);
        $bills = $occurrences->handle($request->user(), CarbonImmutable::now(config('app.reporting_timezone'))->addDays(90));
        $bill = collect($bills)->where('plan_id', $yearlyPayment->id)->firstWhere('scheduled_on', $data['scheduled_on']);
        abort_unless($bill, 404);

        return $occurrences->manualMatches($yearlyPayment, $bill, $bills, $data['month']);
    }

    public function store(SaveYearlyPaymentRequest $request): RedirectResponse
    {
        RecurringExpense::query()->create(['user_id' => $request->user()->getKey(), ...$request->paymentAttributes()]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Recurring expense added.']);

        return $this->redirectToWorkspace('yearly_payments.index');
    }

    public function update(SaveYearlyPaymentRequest $request, RecurringExpense $yearlyPayment, UpdateRecurringPlan $updatePlan): RedirectResponse
    {
        $updatePlan->handle($request->user(), $yearlyPayment, $request->paymentAttributes());
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Recurring expense updated.']);

        return $this->redirectToWorkspace('yearly_payments.index');
    }
}
