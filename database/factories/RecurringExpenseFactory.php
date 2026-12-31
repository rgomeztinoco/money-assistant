<?php

namespace Database\Factories;

use App\Currency;
use App\Models\RecurringExpense;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<RecurringExpense> */
class RecurringExpenseFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->words(3, true),
            'amount_minor' => 240000,
            'currency' => Currency::Pen,
            'cushion_minor' => 0,
            'due_month_day' => null,
            'is_active' => true,
        ];
    }

    public function paused(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }
}
