<?php

namespace App\Http\Requests;

class IndexBudgetsRequest extends ReportingPeriodRequest
{
    public const string MonthPattern = '^(?!0000)[0-9]{4}-(?:0[1-9]|1[0-2])$';

    public const string MonthRule = 'regex:/'.self::MonthPattern.'/D';

    public function rules(): array
    {
        return [...parent::rules(), 'month' => ['nullable', self::MonthRule]];
    }
}
