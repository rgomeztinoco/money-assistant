<?php

namespace App\Actions\RecurringExpenses;

use App\Actions\Debts\RecordDebtEntry;
use App\DebtEntryKind;
use App\MerchantNormalizer;
use App\Models\Debt;
use App\Models\DebtEntry;
use App\Models\RecurringExpense;
use App\Models\RecurringExpenseOccurrence;
use App\Models\Transaction;
use App\Models\User;
use App\MovementDirection;
use App\TransactionKind;
use App\TransferPurpose;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class MatchInstallments
{
    public function __construct(private MerchantNormalizer $normalizer, private DebtInstallments $installments) {}

    public function candidates(RecurringExpense $plan, array $rows, ?string $manualMonth = null): array
    {
        if (! $rows || ! $plan->is_active || $plan->payment_method === 'manual') {
            return $rows;
        }
        $card = $plan->payment_method === 'card';
        $incoming = $rows[0]['incoming'];
        $detached = $plan->debt->entries->filter(fn ($entry) => $entry->installments === [] && $entry->transaction_id && ! $entry->isVoided())->pluck('transaction_id');
        $merchant = $this->normalizer->normalizeOrNull($plan->merchant ?? $plan->name);
        $today = CarbonImmutable::now(config('app.reporting_timezone'));
        $window = $card ? 31 : 3;
        $from = $manualMonth ? $manualMonth.'-01' : CarbonImmutable::parse(min(array_column($rows, 'due_on')))->subDays($window)->toDateString();
        $charges = Transaction::where('user_id', $plan->user_id)->whereNull('voided_at')->where('currency', $plan->currency)
            ->where('direction', $incoming ? MovementDirection::Credit : MovementDirection::Debit)
            ->where('kind', $card ? TransactionKind::Transfer : ($incoming ? TransactionKind::Income : TransactionKind::Spending))
            ->whereBetween('occurred_on', [max($plan->debt->opened_on->toDateString(), $from), $manualMonth ? min($today->toDateString(), CarbonImmutable::parse($from)->endOfMonth()->toDateString()) : $today->toDateString()])
            ->where(fn ($q) => $q->whereDoesntHave('debtEntry')->orWhereIn('id', $detached))->whereDoesntHave('receiptBreakdown')->whereDoesntHave('linkedRefunds')
            ->whereNotIn('id', Debt::where('user_id', $plan->user_id)->whereNotNull('purchase_id')->select('purchase_id'))
            ->whereNotIn('id', RecurringExpenseOccurrence::whereNotNull('transaction_id')
                ->where(fn ($q) => $q->where('recurring_expense_id', '!=', $plan->id)
                    ->orWhereNotIn('scheduled_on', array_column($rows, 'scheduled_on')))
                ->select('transaction_id'))
            ->where(fn ($q) => $q->whereNull('recurring_expense_id')->orWhere('recurring_expense_id', $plan->id))
            ->when($card, fn ($q) => $q->where('transfer_purpose', TransferPurpose::CardPayment))
            ->get()->filter(fn ($t) => $card ? (! $plan->card_label || $t->instrument_label === $plan->card_label) : ($manualMonth || $merchant && $this->normalizer->normalizeOrNull($t->description) === $merchant));
        $used = $card ? DebtEntry::whereIn('card_payment_id', $charges->modelKeys())->groupBy('card_payment_id')->selectRaw('card_payment_id, sum(amount_minor) as used')->pluck('used', 'card_payment_id') : [];
        foreach ($rows as &$row) {
            if ($row['outstanding_minor'] === '0') {
                continue;
            }
            foreach ($charges as $charge) {
                $amount = $charge->amount_minor - ($used[$charge->id] ?? 0);
                if ($amount > 0 && ($manualMonth || abs($charge->occurred_on->diffInDays($row['due_on'])) <= $window)) {
                    $row['candidates'][] = ['id' => $charge->id, 'description' => $charge->description, 'date' => $charge->occurred_on->toDateString(), 'amount_minor' => (string) $amount];
                }
            }
        }

        return $rows;
    }

    public function automatic(User $owner, array $ids): void
    {
        if (! $ids || ! RecurringExpense::whereBelongsTo($owner, 'owner')->whereNotNull('debt_id')->where('payment_method', 'direct')->where('is_active', true)->exists()) {
            return;
        }
        $through = CarbonImmutable::now(config('app.reporting_timezone'))->addDays(3);
        $bills = app(ReadOccurrences::class)->handle($owner, $through, true);
        $claims = [];
        foreach ($bills as $bill) {
            foreach ($bill['candidates'] as $candidate) {
                $claims[$candidate['id']][] = $bill;
            }
            if ($bill['transaction_id']) {
                $claims[$bill['transaction_id']][] = $bill;
            }
        }
        foreach (array_unique($ids) as $id) {
            $matches = $claims[$id] ?? [];
            if (count($matches) !== 1) {
                continue;
            }
            $bill = $matches[0];
            if (! isset($bill['debt_id']) || $bill['payment_method'] !== 'direct' || $bill['manual_only'] || $bill['incoming'] || count($bill['candidates']) !== 1 || $bill['outstanding_minor'] !== $bill['candidates'][0]['amount_minor']) {
                continue;
            }
            $plan = RecurringExpense::whereBelongsTo($owner, 'owner')->lockForUpdate()->find((int) $bill['plan_id']);
            $charge = Transaction::whereBelongsTo($owner, 'owner')->lockForUpdate()->find((int) $id);
            if (! $plan?->debt?->spendsRepayments() || ! $charge || $charge->provisional_fields || ($charge->category_id && $charge->category_id !== $plan->category_id) || $charge->debtEntry()->exists()) {
                continue;
            }
            $this->pay($owner, $plan, $bill, ['transaction_id' => $id]);
        }
    }

    public function pay(User $owner, RecurringExpense $plan, array $bill, array $data): void
    {
        $debt = Debt::whereBelongsTo($owner, 'owner')->lockForUpdate()->findOrFail($plan->debt_id);
        $plan->setRelation('debt', $debt);
        $through = CarbonImmutable::parse(max($bill['due_on'], $bill['scheduled_on']))->max(now());
        if ($data['cover_next'] ?? false) {
            $through = Schedule::lastDate($plan) ?? $through->addYears(100);
        }
        $rows = collect($this->installments->rows($plan, $through))->keyBy('scheduled_on');
        $current = $rows->get($bill['scheduled_on']);
        if (! $current || $current['outstanding_minor'] === '0' || ! $plan->is_active) {
            throw ValidationException::withMessages(['action' => 'This installment is no longer outstanding.']);
        }
        $tx = isset($data['transaction_id']) ? Transaction::whereBelongsTo($owner, 'owner')->whereNull('voided_at')->lockForUpdate()->findOrFail((int) $data['transaction_id']) : null;
        $amount = (int) ($data['paid_minor'] ?? $current['outstanding_minor']);
        $interest = isset($data['interest_minor']) ? (int) $data['interest_minor'] : null;
        if ($interest !== null && $interest > ($tx && $plan->payment_method !== 'card' ? $tx->amount_minor : $amount)) {
            throw ValidationException::withMessages(['interest_minor' => 'Interest cannot exceed the payment.']);
        }
        if ($tx && $plan->payment_method !== 'card') {
            $amount = $tx->amount_minor;
            $entry = $tx->debtEntry()->lockForUpdate()->first();
            if (! $entry) {
                app(RecordDebtEntry::class)->handle($owner, $debt, DebtEntryKind::Repayment, null, null, null, null, $tx->id, interest: $interest, categoryId: $plan->category_id);
                $entry = $tx->debtEntry()->firstOrFail();
            } elseif ($entry->debt_id !== $debt->id || $entry->installments !== []) {
                throw ValidationException::withMessages(['action' => 'This payment is already linked.']);
            }
        } else {
            if ($tx && ($tx->transfer_purpose !== TransferPurpose::CardPayment || $amount > $tx->amount_minor - DebtEntry::where('card_payment_id', $tx->id)->sum('amount_minor'))) {
                throw ValidationException::withMessages(['action' => 'That amount exceeds the unallocated card payment.']);
            }
            $day = $tx?->occurred_on->toDateString() ?? ($data['paid_on'] ?? now(config('app.reporting_timezone'))->toDateString());
            if ($day < $debt->opened_on->toDateString() || $day > now(config('app.reporting_timezone'))->toDateString()) {
                throw ValidationException::withMessages(['paid_on' => 'Choose a posted date on or after opening.']);
            }
            $entry = $debt->entries()->create(['kind' => DebtEntryKind::Repayment, 'card_payment_id' => $tx?->id, 'amount_minor' => $amount, 'occurred_on' => $day, 'principal_minor' => $interest === null ? null : $amount - $interest, 'interest_minor' => $interest ?? 0, 'split_known' => $interest !== null, 'reason' => $tx ? 'Paid through card' : 'Confirmed manually']);
            $debt->ensureNonNegativeBalance('action');
        }
        $first = min($amount, (int) $current['outstanding_minor']);
        $allocations = [$current['scheduled_on'] => $first];
        $amount -= $first;
        foreach ($rows as $row) {
            if (! $amount || ! ($data['cover_next'] ?? false)) {
                break;
            }
            if ([$row['due_on'], $row['scheduled_on']] <= [$current['due_on'], $current['scheduled_on']] || $row['outstanding_minor'] === '0') {
                continue;
            }
            $part = min($amount, (int) $row['outstanding_minor']);
            $allocations[$row['scheduled_on']] = $part;
            $amount -= $part;
        }
        $allocations[$current['scheduled_on']] += $amount;
        $entry->update(['installments' => $allocations]);
    }

    public function undo(RecurringExpense $plan, array $bill): void
    {
        $payment = last($bill['payments']);
        $entry = $plan->debt->entries()->lockForUpdate()->findOrFail((int) $payment['entry_id']);
        if ($entry->transaction_id && $entry->installments === null) {
            $entry->update(['installments' => []]);
        } else {
            $entry->delete();
        }
        RecurringExpenseOccurrence::updateOrCreate(['recurring_expense_id' => $plan->id, 'scheduled_on' => $bill['scheduled_on']], ['transaction_id' => null, 'manual_only' => true]);
    }
}
