<?php

namespace App\Actions\Debts;

use App\Actions\RecurringExpenses\DebtInstallments;
use App\Actions\RecurringExpenses\Schedule;
use App\Models\Debt;
use App\Models\RecurringExpenseOccurrence;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AdjustPaymentPlan
{
    public function __construct(private DebtInstallments $installments) {}

    private function openRows(Debt $debt): array
    {
        $plan = $debt->plan;
        if (! $plan?->is_active || ! ($through = Schedule::lastDate($plan))) {
            return [];
        }
        $plan->setRelation('debt', $debt);

        return array_values(array_filter($this->installments->rows($plan, $through, true), fn ($row) => $row['outstanding_minor'] !== '0'));
    }

    public function pending(Debt $debt): bool
    {
        if (! $debt->plan || $debt->balance()->value() === '0') {
            return false;
        }
        $rows = $this->openRows($debt);

        return $rows && collect($rows)->reduce(fn ($total, $row) => bcadd($total, (string) (int) $row['outstanding_minor']), '0') !== $debt->balance()->value();
    }

    public function handle(Debt $debt, string $strategy): void
    {
        DB::transaction(function () use ($debt, $strategy) {
            $debt = Debt::whereKey($debt->id)->lockForUpdate()->firstOrFail();
            $plan = $debt->plan()->lockForUpdate()->firstOrFail();
            $debt->setRelation('plan', $plan);
            $rows = $this->openRows($debt);
            $balance = (int) $debt->balance()->value();
            if (! $rows || ! $balance) {
                throw ValidationException::withMessages(['strategy' => 'There are no remaining installments.']);
            }
            $last = count($rows) - 1;
            $regular = intdiv($balance, count($rows));
            if ($strategy === 'reduce' && ! $regular) {
                throw ValidationException::withMessages(['strategy' => 'Choose fewer installments for this balance.']);
            }
            foreach ($rows as $i => $row) {
                $amount = $i === $last ? $balance : ($strategy === 'reduce' ? $regular : min($balance, (int) $row['outstanding_minor']));
                $balance -= $amount;
                $total = $amount + (int) $row['paid_minor'];
                RecurringExpenseOccurrence::updateOrCreate(['recurring_expense_id' => $plan->id, 'scheduled_on' => $row['scheduled_on']], ['amount_minor' => $total ?: null, 'skipped' => $total === 0]);
            }
        }, 3);
    }
}
