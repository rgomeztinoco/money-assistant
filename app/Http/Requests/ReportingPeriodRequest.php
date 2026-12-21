<?php

namespace App\Http\Requests;

use App\Currency;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ReportingPeriodRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'currency' => ['nullable', Rule::enum(Currency::class)],
            'period' => ['nullable', Rule::in(['week', 'month', 'quarter', 'year', 'custom'])],
            'anchor' => ['nullable', 'date_format:Y-m-d'],
            'preset' => ['nullable', Rule::in(['this_month', 'last_month', 'rolling_30', 'custom'])],
            'date_from' => [Rule::requiredIf($this->input('preset') === 'custom' || $this->input('period') === 'custom'), 'nullable', 'date_format:Y-m-d'],
            'date_to' => [Rule::requiredIf($this->input('preset') === 'custom' || $this->input('period') === 'custom'), 'nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ];
    }

    public function after(): array
    {
        return [self::checkRange(...)];
    }

    public static function checkRange(Validator $validator): void
    {
        $data = $validator->getData();
        if ($validator->errors()->hasAny(['date_from', 'date_to']) || ! isset($data['date_from'], $data['date_to'])) {
            return;
        }

        if (CarbonImmutable::parse($data['date_to'])->gte(CarbonImmutable::parse($data['date_from'])->addYearWithOverflow())) {
            $validator->errors()->add('date_to', 'Select a range of one year or less.');
        }
    }
}
