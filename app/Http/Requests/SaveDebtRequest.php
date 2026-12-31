<?php

namespace App\Http\Requests;

use App\Currency;
use App\DebtDirection;
use App\Models\Debt;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveDebtRequest extends FormRequest
{
    /** @return array{name: string, counterparty: string, direction: string, currency: string, opening_balance_minor: int|string, opened_on: string, monthly_target_minor: int|null} */
    public function debtData(): array
    {
        return ['name' => $this->string('name')->toString(), 'counterparty' => $this->string('counterparty')->toString(),
            'direction' => $this->string('direction')->toString(), 'currency' => $this->string('currency')->toString(),
            'opening_balance_minor' => $this->integer('opening_balance_minor'), 'opened_on' => $this->string('opened_on')->toString(), 'monthly_target_minor' => $this->filled('monthly_target_minor') ? $this->integer('monthly_target_minor') : null];
    }

    public function authorize(): bool
    {
        $debt = $this->route('debt');

        return $this->user() !== null && ($debt === null || ($debt instanceof Debt && $debt->user_id === $this->user()->id));
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('user_id', $this->user()->id)->whereNull('archived_at')],
            'repayment_mode' => ['sometimes', Rule::in(['spending', 'financed'])],
            'purchase_id' => ['nullable', 'integer'],
            'plan_mode' => ['sometimes', Rule::in(['count', 'date', 'fixed', 'link', 'keep', 'unlink'])],
            'plan_id' => ['required_if:plan_mode,link', 'nullable', 'integer'],
            'installment_count' => ['required_if:plan_mode,count', 'nullable', 'integer', 'min:1', 'max:1200'],
            'first_due_on' => ['required_if:plan_mode,count,date,fixed', 'nullable', 'date_format:Y-m-d', 'after_or_equal:opened_on'],
            'payoff_on' => ['required_if:plan_mode,date', 'nullable', 'date_format:Y-m-d', 'after_or_equal:first_due_on'],
            'payment_minor' => ['required_if:plan_mode,fixed', 'nullable', 'integer', 'min:1', 'max:'.PHP_INT_MAX],
            'merchant' => ['nullable', 'string', 'max:255'],
            'plan_type' => ['sometimes', Rule::in(['goal', 'obligation'])],
            'payment_method' => ['sometimes', Rule::in(['direct', 'card', 'manual'])],
            'card_label' => ['nullable', 'string', 'max:100'],
            'name' => ['required', 'string', 'max:255', 'not_regex:/^\s*$/'],
            'counterparty' => ['required', 'string', 'max:255', 'not_regex:/^\s*$/'],
            'direction' => ['required', Rule::enum(DebtDirection::class)],
            'currency' => ['required', Rule::enum(Currency::class)],
            'opening_balance_minor' => ['required', 'regex:/^\d+$/D', 'integer', 'min:0', 'max:'.PHP_INT_MAX],
            'opened_on' => ['required', 'date_format:Y-m-d'],
            'monthly_target_minor' => ['nullable', 'regex:/^\d+$/D', 'integer', 'min:1', 'max:'.PHP_INT_MAX]];
    }
}
