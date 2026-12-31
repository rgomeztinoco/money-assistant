<?php

namespace App\Actions\RecurringExpenses;

use App\Actions\Categorization\ReadCategoryTaxonomy;
use App\Actions\Debts\AdjustPaymentPlan;
use App\Actions\YearlyPayments\ReadYearlyPaymentPlan;
use App\DebtDirection;
use App\Models\RecurringExpense;
use App\Models\User;
use Carbon\CarbonImmutable;

final class ReadRecurringPlan
{
    public function __construct(private ReadYearlyPaymentPlan $annual, private ReadCategoryTaxonomy $taxonomy, private ReadOccurrences $occurrences) {}

    public function handle(User $owner, bool $withBills = true): array
    {
        $plan = $this->annual->handle($owner);
        $annual = collect($plan['commitments'])->keyBy('id');
        $payments = RecurringExpense::query()->whereBelongsTo($owner, 'owner')->with(['debt.entries.transaction', 'debt.entries.cardPayment', 'debt.plan'])->orderBy('id')->get();
        $bills = $withBills ? $this->occurrences->handle($owner, CarbonImmutable::parse($plan['calculation_date'])->addDays(90), true) : [];
        $upcoming = collect($bills)->whereNotIn('status', ['paid', 'missed'])->groupBy('plan_id');
        $commitments = $payments->map(fn (RecurringExpense $payment) => [
            'id' => $payment->id, 'debt_id' => $payment->debt_id, 'ends_on' => $payment->ends_on, 'occurrence_count' => $payment->occurrence_count,
            'incoming' => $payment->debt?->direction === DebtDirection::Receivable,
            'adjustment_pending' => $payment->debt && app(AdjustPaymentPlan::class)->pending($payment->debt),
            'name' => $payment->name,
            'amount_minor' => (string) $payment->amount_minor,
            'currency' => $payment->currency->value,
            'cushion_minor' => (string) $payment->cushion_minor,
            'target_minor' => $annual->get($payment->id)['target_minor'] ?? (string) $payment->amount_minor,
            'due_month_day' => $payment->due_month_day,
            'next_due_on' => $upcoming->get($payment->id)?->first()['due_on'] ?? ($payment->frequency === 'yearly' ? ($annual->get($payment->id)['next_due_on'] ?? null) : ($payment->first_due_on > $plan['calculation_date'] || ! $withBills ? $payment->first_due_on : null)),
            'is_active' => $payment->is_active,
            'frequency' => $payment->frequency,
            'first_due_on' => $payment->first_due_on,
            'merchant' => $payment->merchant,
            'category_id' => $payment->category_id,
        ])->all();

        return [
            'plan' => $plan,
            'recurring_plans' => $commitments,
            'category_options' => $this->taxonomy->activeOptions($owner),
            'occurrences' => $bills,
        ];
    }
}
