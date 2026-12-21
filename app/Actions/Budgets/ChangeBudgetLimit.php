<?php

namespace App\Actions\Budgets;

use App\Currency;
use App\Models\Budget;
use App\Models\Category;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ChangeBudgetLimit
{
    public function handle(
        User $owner,
        int $categoryId,
        Currency $currency,
        string $month,
        int $limitMinor,
        bool $createOnly = false,
        ?int $expectedBudgetId = null,
    ): ?Budget {
        return DB::transaction(function () use ($owner, $categoryId, $currency, $month, $limitMinor, $createOnly, $expectedBudgetId): ?Budget {
            $category = Category::query()->whereBelongsTo($owner, 'owner')->lockForUpdate()->find($categoryId);
            if ($category === null) {
                throw ValidationException::withMessages(['category_id' => 'Category not found.']);
            }

            $key = ['user_id' => $owner->id, 'category_id' => $categoryId, 'currency' => $currency];
            $current = Budget::query()->where($key)->where('month', '<=', $month)->latest('month')->first();
            $hasLimit = $current !== null && $current->limit_minor > 0;
            if ($expectedBudgetId !== null && (! $hasLimit || $current->id !== $expectedBudgetId)) {
                throw ValidationException::withMessages(['month' => 'This limit changed. Refresh the page to see the current plan.']);
            }
            if ($limitMinor === 0 && ! $hasLimit) {
                return null;
            }
            if (($createOnly || ! $hasLimit) && ! Category::query()->whereKey($categoryId)->availableForAssignment()->exists()) {
                throw ValidationException::withMessages(['category_id' => 'Choose an active Category.']);
            }
            if ($createOnly && $hasLimit && $current->month === $month) {
                throw ValidationException::withMessages(['category_id' => 'This Category already has a limit for the selected month and currency.']);
            }

            return Budget::query()->updateOrCreate([...$key, 'month' => $month], ['limit_minor' => $limitMinor]);
        }, 3);
    }
}
