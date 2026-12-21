<?php

namespace App\Http\Controllers;

use App\Actions\Budgets\ChangeBudgetLimit;
use App\Actions\Budgets\ReadBudgets;
use App\Actions\Budgets\SetCategoryBudgetGroup;
use App\Actions\Reporting\ReportingPeriod;
use App\BudgetGroup;
use App\Currency;
use App\CurrencyAmount;
use App\Http\Requests\IndexBudgetsRequest;
use App\Models\Budget;
use App\Models\Category;
use App\Models\User;
use App\Rules\CurrencyAmountRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class BudgetController extends Controller
{
    public function __construct(private ChangeBudgetLimit $changeLimit) {}

    public function index(IndexBudgetsRequest $request, ReadBudgets $readBudgets): Response
    {
        $filters = $request->validated();
        $month = $filters['month'] ?? null;
        if (isset($month) && ! isset($filters['period'])) {
            $filters['period'] = 'month';
            $filters['anchor'] = $month.'-01';
        }
        $period = ReportingPeriod::fromFilters($filters);

        return Inertia::render('budgets/index', $readBudgets->handle(
            $request->user(),
            isset($filters['currency']) ? Currency::from($filters['currency']) : Currency::Pen,
            $period,
        ));
    }

    public function classify(Request $request, string $category, SetCategoryBudgetGroup $classify): RedirectResponse
    {
        $owned = Category::query()->whereBelongsTo($request->user(), 'owner')->findOrFail($category);
        $data = $request->validate([
            'group' => ['present', 'nullable', Rule::enum(BudgetGroup::class)],
        ]);
        $classify->handle($owned, isset($data['group']) ? BudgetGroup::from($data['group']) : null);

        return back();
    }

    public function store(Request $request): RedirectResponse
    {
        $currency = is_string($request->input('currency')) ? Currency::tryFrom($request->input('currency')) : null;
        $data = $request->validate([
            'month' => ['required', IndexBudgetsRequest::MonthRule],
            'currency' => ['required', Rule::enum(Currency::class)],
            'category_id' => ['required', 'integer', 'min:1'],
            'amount' => ['required', 'string', new CurrencyAmountRule($currency, mustBePositive: true)],
        ]);

        $currency = Currency::from($data['currency']);
        $budget = $this->changeLimit->handle(
            $request->user(), (int) $data['category_id'], $currency, $data['month'],
            CurrencyAmount::minorUnits($data['amount'], $currency), createOnly: true,
        );
        assert($budget instanceof Budget);

        return $this->redirectToPlan($budget, 'Budget limit added.');
    }

    public function update(Request $request, string $budget): RedirectResponse
    {
        $limit = $this->ownedBudget($request->user(), $budget);
        $data = $request->validate([
            'amount' => ['required', 'string', new CurrencyAmountRule($limit->currency, mustBePositive: true)],
        ]);

        $limit = $this->recordChange($request, $limit, CurrencyAmount::minorUnits($data['amount'], $limit->currency));

        return $this->redirectToPlan($limit, 'Budget limit updated.');
    }

    public function destroy(Request $request, string $budget): RedirectResponse
    {
        $limit = $this->ownedBudget($request->user(), $budget);
        $limit = $this->recordChange($request, $limit, 0);

        return $this->redirectToPlan($limit, 'Budget limit removed.');
    }

    private function recordChange(Request $request, Budget $limit, int $amount): Budget
    {
        $data = $request->validate(['month' => ['sometimes', 'required', IndexBudgetsRequest::MonthRule]]);
        $month = $data['month'] ?? $limit->month;

        $change = $this->changeLimit->handle(
            $request->user(), $limit->category_id, $limit->currency, $month, $amount, expectedBudgetId: $limit->id,
        );
        assert($change instanceof Budget);

        return $change;
    }

    private function ownedBudget(User $owner, string $id): Budget
    {
        $id = filter_var($id, FILTER_VALIDATE_INT);
        abort_if($id === false, 404);

        return Budget::query()->whereBelongsTo($owner, 'owner')->findOrFail($id);
    }

    private function redirectToPlan(Budget $budget, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        if (request()->inertia() && url()->previousPath() === '/budgets') {
            return back();
        }

        return to_route('budgets.index', ['month' => $budget->month, 'currency' => $budget->currency->value]);
    }
}
