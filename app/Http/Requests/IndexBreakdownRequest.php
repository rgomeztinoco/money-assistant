<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class IndexBreakdownRequest extends ReportingPeriodRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'category' => ['nullable', 'string', 'regex:/^(uncategorized|(direct:)?[1-9][0-9]*)$/'],
            'day' => ['nullable', 'date_format:Y-m-d'],
            'focus' => ['nullable', Rule::in(['net_spending', 'income', 'savings'])],
            'merchant' => ['nullable', 'string', 'max:255'],
            'attention' => ['nullable', 'boolean'],
            'selected' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
