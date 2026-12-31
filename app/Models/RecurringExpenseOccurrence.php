<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['amount_minor', 'recurring_expense_id', 'scheduled_on', 'rescheduled_to', 'transaction_id', 'skipped', 'manual_only'])]
class RecurringExpenseOccurrence extends Model
{
    protected function casts(): array
    {
        return ['skipped' => 'boolean', 'manual_only' => 'boolean', 'transaction_id' => 'integer'];
    }
}
