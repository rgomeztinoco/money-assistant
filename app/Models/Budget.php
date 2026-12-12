<?php

namespace App\Models;

use App\Currency;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $category_id
 * @property string $month
 * @property Currency $currency
 * @property int $limit_minor
 */
#[Fillable(['user_id', 'category_id', 'month', 'currency', 'limit_minor'])]
class Budget extends Model
{
    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'currency' => Currency::class,
            'limit_minor' => 'integer',
        ];
    }
}
