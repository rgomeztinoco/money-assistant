<?php

namespace App\Actions\RecurringExpenses;

use App\Actions\Categorization\ReadCategoryTaxonomy;
use App\Actions\YearlyPayments\ReadYearlyPaymentPlan;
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
        $payments = RecurringExpense::query()->whereBelongsTo($owner, 'owner')->orderBy('id')->get();
        $bills = $withBills ? $this->occurrences->handle($owner, CarbonImmutable::parse($plan['calculation_date'])->addDays(90), true) : [];
        $upcoming = collect($bills)->whereNull('transaction_id')->groupBy('plan_id');
        $commitments = $payments->map(fn (RecurringExpense $payment) => [
            'id' => $payment->id,
            'name' => $payment->name,
            'amount_minor' => (string) $payment->amount_minor,
            'currency' => $payment->currency->value,
            'cushion_minor' => (string) $payment->cushion_minor,
            'target_minor' => $annual->get($payment->id)['target_minor'] ?? (string) $payment->amount_minor,
            'due_month_day' => $payment->due_month_day,
            'next_due_on' => $upcoming->get($payment->id)?->first()['due_on'] ?? $annual->get($payment->id)['next_due_on'] ?? $payment->first_due_on,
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
