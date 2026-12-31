<?php

namespace App\Http\Controllers;

use App\Actions\RecurringExpenses\ReadRecurringPlan;
use App\Http\Requests\LinkTransactionYearlyPaymentRequest;
use App\Models\RecurringExpense;
use App\Models\Transaction;
use App\TransactionKind;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class TransactionYearlyPaymentController extends Controller
{
    public function show(Request $request, Transaction $transaction, ReadRecurringPlan $plan): JsonResponse
    {
        abort_unless($transaction->user_id === $request->user()->getKey(), 403);
        abort_unless($transaction->kind === TransactionKind::Spending && $transaction->voided_at === null, 403);

        $data = $plan->handle($request->user(), false);

        return response()->json(['category_options' => $data['category_options'], 'category_id' => $transaction->category_id,
            'commitments' => $data['recurring_plans'],
            'yearly_payment_id' => $transaction->recurring_expense_id,
        ]);
    }

    public function store(LinkTransactionYearlyPaymentRequest $request, Transaction $transaction): RedirectResponse
    {
        DB::transaction(function () use ($request, $transaction): void {
            $transaction = Transaction::query()->whereKey($transaction->id)->lockForUpdate()->firstOrFail();

            if ($transaction->voided_at !== null || $transaction->kind !== TransactionKind::Spending) {
                throw ValidationException::withMessages(['yearly_payment_id' => 'Choose an active Spending Transaction.']);
            }

            if ($transaction->recurring_expense_id !== null) {
                throw ValidationException::withMessages(['yearly_payment_id' => 'This Transaction is already linked to a recurring expense.']);
            }

            $payment = $request->filled('yearly_payment_id')
                ? RecurringExpense::query()->whereBelongsTo($request->user(), 'owner')->findOrFail($request->integer('yearly_payment_id'))
                : RecurringExpense::query()->create(['user_id' => $request->user()->getKey(), ...$request->paymentAttributes()]);

            $transaction->recurringExpense()->associate($payment);
            $transaction->save();
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Recurring expense linked.']);

        return $this->redirectToWorkspace('yearly_payments.index');
    }
}
