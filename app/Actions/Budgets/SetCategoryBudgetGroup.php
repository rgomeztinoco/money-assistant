<?php

namespace App\Actions\Budgets;

use App\BudgetGroup;
use App\Models\Category;

final class SetCategoryBudgetGroup
{
    public function handle(Category $category, ?BudgetGroup $group): void
    {
        $category->budget_group = $group?->value;
        $category->saveQuietly();
    }
}
