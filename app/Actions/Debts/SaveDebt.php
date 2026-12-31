<?php

namespace App\Actions\Debts;

use App\DebtEntryKind;
use App\Models\Debt;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SaveDebt
{
    public function __construct(private SavePaymentPlan $plans) {}

    /** @param array{name: string, counterparty: string, direction: string, currency: string, opening_balance_minor: int|string, opened_on: string, monthly_target_minor: int|null} $data */
    public function handle(User $owner, ?Debt $debt, array $data, array $options = []): Debt
    {
        return DB::transaction(function () use ($owner, $debt, $data, $options): Debt {
            $debt = $debt === null ? new Debt : Debt::query()->whereBelongsTo($owner, 'owner')->whereKey($debt->id)->lockForUpdate()->firstOrFail();
            if ($debt->exists && ($debt->entries()->exists() || $debt->plan()->exists())) {
                if ($data['currency'] !== $debt->currency->value || $data['direction'] !== $debt->direction->value) {
                    throw ValidationException::withMessages(['currency' => 'Currency and debt direction cannot change while history exists.']);
                }
                if ($debt->entries()->where('occurred_on', '<', $data['opened_on'])->exists()) {
                    throw ValidationException::withMessages(['opened_on' => 'The opening date cannot be after debt history.']);
                }
            }
            $configureHistory = $debt->exists && ! $debt->repayment_mode && ($options['plan_mode'] ?? null) === 'link' && ($options['repayment_mode'] ?? null) === 'spending';
            if (isset($options['repayment_mode']) || isset($options['plan_mode'])) {
                $mode = $options['repayment_mode'] ?? $debt->repayment_mode ?? 'spending';
                if ($debt->repayment_mode && $mode !== $debt->repayment_mode && ($debt->purchase_id || $debt->entries()->exists())) {
                    throw ValidationException::withMessages(['repayment_mode' => 'Repayment reporting cannot change while a purchase or payment is linked.']);
                }
                $debt->repayment_mode = $mode;
            }
            if ($debt->exists && $debt->plan && $data['opened_on'] > $debt->plan->first_due_on) {
                throw ValidationException::withMessages(['opened_on' => 'The opening date must be on or before the first installment.']);
            }
            $debt->fill([...$data, 'user_id' => $owner->id, 'name' => Str::squish($data['name']), 'counterparty' => Str::squish($data['counterparty'])]);
            $balanceChanged = $debt->isDirty('opening_balance_minor');
            $debt->save();
            if ($balanceChanged) {
                $debt->ensureNonNegativeBalance('opening_balance_minor');
            }
            if ($debt->wasChanged('name')) {
                Transaction::query()->whereBelongsTo($owner, 'owner')
                    ->whereIn('id', $debt->entries()->select('transaction_id'))
                    ->update(['updated_at' => now()]);
            }

            if ($debt->repayment_mode || isset($options['plan_mode'])) {
                $this->plans->handle($owner, $debt, $options);
                if ($configureHistory && $debt->spendsRepayments()) {
                    foreach ($debt->entries()->where('kind', DebtEntryKind::Repayment)->whereNotNull('transaction_id')->with('transaction')->get() as $entry) {
                        app(UpdateDebtEntry::class)->handle($owner, $debt, $entry, $entry->occurred_on, $entry->amount_minor, $entry->transaction->description, null, $entry->principal_minor, $entry->interest_minor, $debt->category_id);
                    }
                }
            }

            return $debt;
        });
    }
}
