<?php

namespace App\Models;

use App\Currency;
use Database\Factories\RecurringExpenseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property int $amount_minor
 * @property Currency $currency
 * @property int $cushion_minor
 * @property string|null $due_month_day
 * @property bool $is_active
 */
#[Fillable(['debt_id', 'ends_on', 'occurrence_count', 'final_amount_minor', 'plan_type', 'payment_method', 'card_label', 'user_id', 'name', 'amount_minor', 'currency', 'cushion_minor', 'due_month_day', 'is_active', 'frequency', 'category_id', 'first_due_on', 'merchant', 'paused_on'])]
class RecurringExpense extends Model
{
    /** @use HasFactory<RecurringExpenseFactory> */
    use HasFactory;

    protected $attributes = ['debt_id' => null, 'ends_on' => null, 'occurrence_count' => null, 'final_amount_minor' => null, 'plan_type' => 'obligation', 'payment_method' => 'direct', 'card_label' => null, 'frequency' => 'yearly', 'first_due_on' => null, 'category_id' => null, 'merchant' => null, 'paused_on' => null];

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<Debt, $this> */
    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class);
    }

    /** @return HasMany<Transaction, $this> */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'category_id' => 'integer',
            'amount_minor' => 'integer',
            'currency' => Currency::class,
            'cushion_minor' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
