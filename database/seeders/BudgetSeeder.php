<?php

namespace Database\Seeders;

use App\Actions\Reporting\ReportingPeriod;
use App\Currency;
use App\Models\Budget;
use App\Models\User;
use Illuminate\Database\Seeder;

class BudgetSeeder extends Seeder
{
    public function run(): void
    {
        $owner = User::query()->where('email', 'test@example.com')->first();
        if ($owner === null) {
            return;
        }

        $categories = $owner->categories()->availableForAssignment()->orderBy('id')->limit(2)->get();
        foreach ($categories as $category) {
            Budget::query()->firstOrCreate([
                'user_id' => $owner->id,
                'category_id' => $category->id,
                'month' => ReportingPeriod::today()->format('Y-m'),
                'currency' => Currency::Pen,
            ], ['limit_minor' => $category->parent_id === null ? 50000 : 20000]);
        }
    }
}
