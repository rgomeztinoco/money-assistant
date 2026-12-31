<?php

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('upgrading yearly payments preserves annual savings and linked transactions in both directions', function () {
    $owner = User::factory()->create();
    $charge = Transaction::factory()->for($owner, 'owner')->spending()->create();
    $migration = require database_path('migrations/2026_12_31_000001_extend_yearly_payments_for_recurring_expenses.php');
    $migration->down();

    $annual = [
        'user_id' => $owner->id, 'name' => 'Insurance', 'is_active' => false,
        'amount_minor' => 240000, 'currency' => 'PEN', 'cushion_minor' => 12000, 'due_month_day' => '11-15',
    ];
    $id = DB::table('yearly_payments')->insertGetId($annual);
    DB::table('transactions')->where('id', $charge->id)->update(['yearly_payment_id' => $id]);

    $migration->up();

    expect(Schema::hasTable('yearly_payments'))->toBeFalse()
        ->and(Schema::hasTable('recurring_occurrences'))->toBeFalse()
        ->and($charge->fresh()->recurringExpense->id)->toBe($id);
    $this->assertDatabaseHas('recurring_expenses', [...$annual, 'id' => $id, 'frequency' => 'yearly']);
    $this->assertDatabaseCount('recurring_expense_occurrences', 0);

    $migration->down();

    $this->assertDatabaseHas('yearly_payments', [...$annual, 'id' => $id]);
    $this->assertDatabaseHas('transactions', ['id' => $charge->id, 'yearly_payment_id' => $id]);
    expect(Schema::hasTable('recurring_expense_occurrences'))->toBeFalse();

    $migration->up();
    DB::table('recurring_expense_occurrences')->insert(['recurring_expense_id' => $id, 'scheduled_on' => '2027-11-15']);
    DB::table('recurring_expenses')->where('id', $id)->delete();
    $this->assertDatabaseCount('recurring_expense_occurrences', 0);
    $this->assertDatabaseHas('transactions', ['id' => $charge->id, 'recurring_expense_id' => null]);
});
