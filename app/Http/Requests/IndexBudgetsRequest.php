<?php

namespace App\Http\Requests;

class IndexBudgetsRequest extends ReportingPeriodRequest
{
    public const string MonthRule = 'regex:/\A(?!0000)[0-9]{4}-(?:0[1-9]|1[0-2])\z/';

    public function rules(): array
    {
        return [...parent::rules(), 'month' => ['nullable', self::MonthRule]];
    }
}
