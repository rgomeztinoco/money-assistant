<?php

namespace App\Actions\Budgets;

use App\ExactInteger;

final readonly class BudgetEntry
{
    public function __construct(
        public string $date,
        public ?int $categoryId,
        public ExactInteger $amount,
        public string $description,
        public bool $recurring,
        public bool $financed = false,
        public bool $installment = false,
    ) {}

    public function details(): array
    {
        return ['date' => $this->date, 'description' => $this->description, 'amount_minor' => $this->amount->value(), 'installment' => $this->installment];
    }
}
