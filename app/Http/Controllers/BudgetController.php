<?php

namespace App\Http\Controllers;

use App\Actions\Budgets\ReadBudgets;
use App\Currency;
use App\CurrencyAmount;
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
    private const string MonthRule = 'regex:/\A(?!0000)[0-9]{4}-(?:0[1-9]|1[0-2])\z/';

    public function index(Request $request, ReadBudgets $readBudgets): Response
    {
        $filters = $request->validate([
            'month' => ['nullable', self::MonthRule],
            'currency' => ['nullable', Rule::enum(Currency::class)],
        ]);

        return Inertia::render('budgets/index', $readBudgets->handle(
            $request->user(),
            isset($filters['currency']) ? Currency::from($filters['currency']) : Currency::Pen,
            $filters['month'] ?? null,
        ));
    }

    public function store(Request $request): RedirectResponse
    {
        $currency = is_string($request->input('currency')) ? Currency::tryFrom($request->input('currency')) : null;
        $data = $request->validate([
            'month' => ['required', self::MonthRule],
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

            if (! $budget->wasRecentlyCreated) {
                throw ValidationException::withMessages(['category_id' => 'This Category already has a limit for the selected month and currency.']);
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

        $limit->update(['limit_minor' => CurrencyAmount::minorUnits($data['amount'], $limit->currency)]);

        return $this->redirectToPlan($limit, 'Budget limit updated.');
    }

    public function destroy(Request $request, string $budget): RedirectResponse
    {
        $limit = $this->ownedBudget($request->user(), $budget);
        $limit->delete();

        return $this->redirectToPlan($limit, 'Budget limit removed.');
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

        return to_route('budgets.index', ['month' => $budget->month, 'currency' => $budget->currency->value]);
    }
}
