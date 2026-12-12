<?php

namespace Database\Factories;

use App\Actions\Reporting\ReportingPeriod;
use App\Currency;
use App\Models\Budget;
use App\Models\Category;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Budget> */
class BudgetFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'category_id' => fn (array $attributes): int => Category::factory()->create([
                'user_id' => $attributes['user_id'],
            ])->id,
            'month' => ReportingPeriod::today()->format('Y-m'),
            'currency' => Currency::Pen,
            'limit_minor' => 50000,
        ];
    }
}
