<?php

namespace App\Http\Requests;

use App\Actions\RecurringExpenses\Schedule;
use App\Currency;
use App\CurrencyAmount;
use App\Models\RecurringExpense;
use App\Models\Transaction;
use App\Rules\CurrencyAmountRule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SaveYearlyPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $payment = $this->route('yearly_payment');

        return $this->user() !== null && ($payment === null ||
            ($payment instanceof RecurringExpense && $payment->user_id === $this->user()->getKey()));
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        $currency = is_string($this->input('currency')) ? Currency::tryFrom($this->input('currency')) : null;

        return [
            'frequency' => ['sometimes', Rule::in(['weekly', 'monthly', 'yearly'])],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('user_id', $this->user()->getKey())->whereNull('archived_at')],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'prohibits:occurrence_count'],
            'occurrence_count' => ['nullable', 'integer', 'min:1', 'max:1200'],
            'merchant' => ['nullable', 'string', 'max:255'],
            'first_due_on' => ['required_if:frequency,weekly,monthly', 'nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
            'name' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'string', new CurrencyAmountRule($currency, mustBePositive: true)],
            'currency' => ['required', Rule::enum(Currency::class)],
            'cushion' => ['nullable', 'string', new CurrencyAmountRule($currency), 'regex:/^\d+(?:\.\d{1,2})?$/D'],
            'due_month_day' => ['nullable', 'string', 'regex:/^\d{2}-\d{2}$/D', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) || ! preg_match('/^(\d{2})-(\d{2})$/D', $value, $parts) || ! checkdate((int) $parts[1], (int) $parts[2], 2000)) {
                    $fail('Enter a valid month and day (MM-DD).');
                }
            }],
        ];
    }

    public function paymentAttributes(): array
    {
        $data = $this->validated();
        $source = $this->route('transaction');
        $transaction = $source instanceof Transaction ? $source : null;
        $currency = Currency::from($data['currency']);
        $frequency = $data['frequency'] ?? 'yearly';
        $yearly = $frequency === 'yearly';
        $due = $yearly ? ($data['due_month_day'] ?? null) : null;
        $first = $data['first_due_on'] ?? null;
        $existing = $this->route('yearly_payment');
        if ($yearly && $due && ! $first) {
            $today = CarbonImmutable::parse(now(config('app.reporting_timezone'))->toDateString());
            $anchor = $transaction?->occurred_on;
            $year = $anchor ? $anchor->year + 1 : $today->year;
            if ($existing instanceof RecurringExpense && $existing->due_month_day === $due && $existing->first_due_on) {
                $first = $existing->first_due_on;
            } else {
                $first = Schedule::anniversary($due, $year)->toDateString();
                if (! $anchor && $first < $today->toDateString()) {
                    $first = Schedule::anniversary($due, $year + 1)->toDateString();
                }
            }
        }

        if ((isset($data['ends_on']) || isset($data['occurrence_count'])) && ! $first) {
            throw ValidationException::withMessages(['first_due_on' => 'Choose a due date for a finite schedule.']);
        }
        if (isset($data['ends_on']) && $data['ends_on'] < $first) {
            throw ValidationException::withMessages(['ends_on' => 'The end date must include the first payment.']);
        }

        return [
            'ends_on' => $data['ends_on'] ?? null, 'occurrence_count' => $data['occurrence_count'] ?? null, 'name' => $data['name'],
            'amount_minor' => CurrencyAmount::minorUnits($data['amount'], $currency),
            'currency' => $currency->value,
            'cushion_minor' => $yearly ? CurrencyAmount::minorUnits($data['cushion'] ?? '0', $currency) : 0,
            'frequency' => $frequency, 'category_id' => $data['category_id'] ?? null, 'merchant' => $data['merchant'] ?? $transaction?->description,
            'first_due_on' => $first, 'due_month_day' => $yearly ? ($due ?? ($first ? substr($first, 5) : null)) : null,
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['due_month_day.regex' => 'Enter a valid month and day (MM-DD).', 'cushion.regex' => 'The cushion must be a nonnegative amount with at most two decimal places.'];
    }
}
