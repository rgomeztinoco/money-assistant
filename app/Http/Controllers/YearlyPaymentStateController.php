<?php

namespace App\Http\Controllers;

use App\Actions\RecurringExpenses\ReadOccurrences;
use App\Actions\RecurringExpenses\Schedule;
use App\Http\Requests\ChangeYearlyPaymentStateRequest;
use App\Models\RecurringOccurrence;
use App\Models\YearlyPayment;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class YearlyPaymentStateController extends Controller
{
    public function update(ChangeYearlyPaymentStateRequest $request, YearlyPayment $yearlyPayment, ReadOccurrences $occurrences): RedirectResponse
    {
        $active = $request->boolean('is_active');
        $today = CarbonImmutable::now(config('app.reporting_timezone'))->startOfDay();
        DB::transaction(function () use ($request, $yearlyPayment, $active, $today, $occurrences) {
            $yearlyPayment = YearlyPayment::query()->whereKey($yearlyPayment->id)->lockForUpdate()->firstOrFail();
            if ($active === $yearlyPayment->is_active) {
                return;
            }
            if (! $active) {
                $occurrences->preserveMatches($request->user(), $yearlyPayment);
            }
            if ($active && $yearlyPayment->paused_on) {
                foreach (Schedule::dates($yearlyPayment, $today->subDay()) as $date) {
                    if ($date >= $yearlyPayment->paused_on) {
                        RecurringOccurrence::query()->firstOrCreate(['yearly_payment_id' => $yearlyPayment->id, 'scheduled_on' => $date], ['skipped' => true]);
                    }
                }
            }
            $yearlyPayment->update(['is_active' => $active, 'paused_on' => $active ? null : ($yearlyPayment->paused_on ?? $today->toDateString())]);
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => $active ? 'Recurring expense resumed.' : 'Recurring expense paused.']);

        return to_route('yearly_payments.index');
    }
}
