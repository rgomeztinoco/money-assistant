<?php

namespace App\Http\Controllers;

use App\Actions\Categorization\ReadCategoryTaxonomy;
use App\Actions\Debts\AdjustPaymentPlan;
use App\Actions\Debts\ReadDebts;
use App\Actions\Debts\SaveDebt;
use App\Actions\Debts\SettleDebt;
use App\DebtEntryKind;
use App\Http\Requests\SaveDebtRequest;
use App\Models\Debt;
use App\Models\RecurringExpense;
use App\Models\Transaction;
use App\MovementDirection;
use App\TransactionKind;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class DebtController extends Controller
{
    public function __construct(private SaveDebt $saveDebt, private ReadDebts $readDebts, private ReadCategoryTaxonomy $readCategoryTaxonomy) {}

    public function index(Request $request): Response
    {
        $purchase = $request->filled('purchase') ? Transaction::whereBelongsTo($request->user(), 'owner')->where('kind', TransactionKind::Spending)->whereNull('voided_at')->findOrFail($request->integer('purchase'), ['id', 'amount_minor', 'currency', 'description', 'occurred_on']) : null;
        $debts = Debt::whereBelongsTo($request->user(), 'owner')->with(['entries.transaction', 'entries.cardPayment', 'plan'])->orderBy('name')->get();

        return Inertia::render('debts/index', [...$this->choices($request), 'purchase' => $purchase ? ['id' => $purchase->id, 'amount_minor' => (string) $purchase->amount_minor, 'currency' => $purchase->currency->value, 'description' => $purchase->description, 'occurred_on' => $purchase->occurred_on->toDateString()] : null, 'debts' => $debts->map(fn (Debt $debt) => $this->viewData($debt)), 'today' => now(config('app.reporting_timezone'))->toDateString()]);
    }

    public function store(SaveDebtRequest $request): RedirectResponse
    {
        $debt = $this->saveDebt->handle($request->user(), null, $request->debtData(), $request->validated());

        return to_route('debts.show', $debt);
    }

    public function update(SaveDebtRequest $request, Debt $debt): RedirectResponse
    {
        $this->saveDebt->handle($request->user(), $debt, $request->debtData(), $request->validated());

        return redirect()->back(fallback: route('debts.show', $debt));
    }

    public function adjust(Request $request, Debt $debt, AdjustPaymentPlan $adjust): RedirectResponse
    {
        abort_unless($debt->user_id === $request->user()->id, 404);
        $data = $request->validate(['strategy' => ['required', 'in:finish,reduce']]);
        $adjust->handle($debt, $data['strategy']);

        return back();
    }

    public function settle(Request $request, Debt $debt, SettleDebt $settleDebt): RedirectResponse
    {
        $settleDebt->handle($request->user(), $debt);

        return to_route('debts.index');
    }

    public function show(Request $request, Debt $debt): Response
    {
        abort_unless($debt->user_id === $request->user()->id, 404);

        return Inertia::render('debts/show', [...$this->choices($request), 'debt' => $this->viewData($debt), 'today' => now(config('app.reporting_timezone'))->toDateString(), 'entries' => $this->readDebts->entries($debt)]);
    }

    private function choices(Request $request): array
    {
        return ['category_options' => $this->readCategoryTaxonomy->activeOptions($request->user()), 'plan_options' => RecurringExpense::whereBelongsTo($request->user(), 'owner')->whereNull('debt_id')->whereNotNull('first_due_on')->get(['id', 'name', 'currency', 'category_id', 'first_due_on'])];
    }

    private function viewData(Debt $debt): array
    {
        $payments = $debt->entries->filter(fn ($entry) => $entry->kind === DebtEntryKind::Repayment && ! $entry->isVoided());
        $interest = $payments->where('split_known', true)->reduce(fn ($sum, $entry) => bcadd($sum, (string) $entry->interest_minor), '0');

        return [...$this->readDebts->debtData($debt), 'repayment_mode' => $debt->repayment_mode, 'category_id' => $debt->category_id, 'adjustment_pending' => app(AdjustPaymentPlan::class)->pending($debt), 'interest_total' => $interest, 'unknown_splits' => $payments->where('split_known', false)->count(), 'plan' => $debt->plan?->only(['id', 'name', 'plan_type', 'payment_method', 'card_label', 'first_due_on', 'occurrence_count'])];
    }

    public function transactions(Request $request, Debt $debt): JsonResponse
    {
        abort_unless($debt->user_id === $request->user()->id, 404);
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'direction' => ['required', Rule::enum(MovementDirection::class)],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ]);
        $transactions = $this->readDebts->transactionOptions($request->user(), $debt, MovementDirection::from($validated['direction']), trim($validated['search'] ?? ''), (int) ($validated['page'] ?? 1));

        return response()->json(['transactions' => array_slice($transactions, 0, 50), 'has_more' => count($transactions) > 50]);
    }
}
