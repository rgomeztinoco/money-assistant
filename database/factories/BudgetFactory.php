<?php

namespace Database\Factories;

use App\Currency;
use App\Models\Category;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class BudgetFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'category_id' => fn (array $attributes): int => Category::factory()->create([
                'user_id' => $attributes['user_id'],
            ])->id,
            'month' => now(config('app.reporting_timezone'))->format('Y-m'),
            'currency' => Currency::Pen,
            'limit_minor' => 50000,
        ];
    }
}
