<?php

namespace App\Http\Controllers;

use App\Actions\Budgets\ReadBudgets;
use App\Actions\Reporting\ReportingPeriod;
use App\Currency;
use App\CurrencyAmount;
use App\Http\Requests\IndexBudgetsRequest;
use App\Models\Budget;
use App\Models\Category;
use App\Models\User;
use App\Rules\CurrencyAmountRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class BudgetController extends Controller
{
    public function index(IndexBudgetsRequest $request, ReadBudgets $readBudgets): Response
    {
        $filters = $request->validated();
        $month = $filters['month'] ?? null;
        if (isset($month) && ! isset($filters['period'])) {
            $filters['period'] = 'month';
            $filters['anchor'] = $month.'-01';
        }
        $period = ReportingPeriod::fromFilters($filters);
        if ($period->dateFrom->diffInDays($period->dateTo) > 3660) {
            throw ValidationException::withMessages(['date_to' => 'Select a range of ten years or less.']);
        }

        return Inertia::render('budgets/index', $readBudgets->handle(
            $request->user(),
            isset($filters['currency']) ? Currency::from($filters['currency']) : Currency::Pen,
            $period,
        ));
    }

    public function classify(Request $request, string $category): RedirectResponse
    {
        $owned = Category::query()->whereBelongsTo($request->user(), 'owner')->findOrFail($category);
        $data = $request->validate([
            'group' => ['present', 'nullable', Rule::in(['needs', 'wants', 'savings', 'unclassified'])],
        ]);
        $owned->budget_group = $data['group'];
        $owned->saveQuietly();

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

        $owner = $request->user();
        $currency = Currency::from($data['currency']);
        $budget = DB::transaction(function () use ($owner, $currency, $data): Budget {
            $category = Category::query()
                ->whereBelongsTo($owner, 'owner')
                ->whereKey($data['category_id'])
                ->availableForAssignment()
                ->lockForUpdate()
                ->first();

            if ($category === null) {
                throw ValidationException::withMessages(['category_id' => 'Choose an active Category.']);
            }

            $budget = Budget::query()->createOrFirst([
                'user_id' => $owner->id,
                'category_id' => $category->id,
                'month' => $data['month'],
                'currency' => $currency,
            ], [
                'limit_minor' => CurrencyAmount::minorUnits($data['amount'], $currency),
            ]);

            if (! $budget->wasRecentlyCreated && $budget->limit_minor > 0) {
                throw ValidationException::withMessages(['category_id' => 'This Category already has a limit for the selected month and currency.']);
            }

            if (! $budget->wasRecentlyCreated) {
                $budget->update(['limit_minor' => CurrencyAmount::minorUnits($data['amount'], $currency)]);
            }

            return $budget;
        }, 3);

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

        return DB::transaction(function () use ($limit, $month, $amount): Budget {
            Category::query()->where('user_id', $limit->user_id)->lockForUpdate()->findOrFail($limit->category_id);
            $key = ['user_id' => $limit->user_id, 'category_id' => $limit->category_id, 'currency' => $limit->currency];
            $current = Budget::query()->where($key)->where('month', '<=', $month)->latest('month')->first();
            if ($current === null || $current->id !== $limit->id || $current->limit_minor <= 0) {
                throw ValidationException::withMessages(['month' => 'This limit changed. Refresh the page to see the current plan.']);
            }

            return Budget::query()->updateOrCreate([...$key, 'month' => $month], ['limit_minor' => $amount]);
        }, 3);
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
