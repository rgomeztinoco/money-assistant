<?php

namespace App\Actions\Ledger;

use App\Actions\Categorization\ApplyMerchantRuleToTransaction;
use App\Actions\RecurringExpenses\MatchInstallments;
use App\CategoryAssignmentProvenance;
use App\Currency;
use App\IncomeSource;
use App\Models\Transaction;
use App\Models\User;
use App\MovementDirection;
use App\ReviewableTransactionField;
use App\TransactionKind;
use App\TransferPurpose;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class RecordManualTransaction
{
    public function __construct(
        private ApplyMerchantRuleToTransaction $applyMerchantRuleToTransaction,
    ) {}

    /**
     * @param  list<ReviewableTransactionField>  $provisionalFields
     */
    public function handle(
        User $owner,
        CarbonImmutable $occurredOn,
        mixed $amountMinor,
        Currency $currency,
        TransactionKind $kind,
        string $description,
        ?MovementDirection $direction = null,
        ?IncomeSource $incomeSource = null,
        ?TransferPurpose $transferPurpose = null,
        array $provisionalFields = [],
        ?string $instrumentLabel = null,
        ?string $instrumentLastFour = null,
        ?int $categoryId = null,
        bool $categorySpecified = false,
    ): Transaction {
        if (! is_int($amountMinor) || $amountMinor <= 0) {
            throw new InvalidArgumentException('A Transaction amount must be positive.');
        }

        $description = Str::squish($description);

        if ($description === '') {
            throw new InvalidArgumentException('A short description is required.');
        }

        $direction ??= match ($kind) {
            TransactionKind::Spending, TransactionKind::Transfer, TransactionKind::Debt => MovementDirection::Debit,
            TransactionKind::Refund, TransactionKind::Income => MovementDirection::Credit,
        };

        return DB::transaction(function () use ($owner, $occurredOn, $amountMinor, $currency, $kind, $direction, $description, $incomeSource, $transferPurpose, $provisionalFields, $instrumentLabel, $instrumentLastFour, $categoryId, $categorySpecified): Transaction {
            if ($categoryId !== null && $kind->supportsCategory()) {
                $category = $owner->categories()->whereKey($categoryId)->availableForAssignment()->lockForUpdate()->first();
                if ($category === null) {
                    throw ValidationException::withMessages(['category_id' => 'Choose an active Category owned by you.']);
                }
            }

            $transaction = Transaction::create([
                'user_id' => $owner->getKey(),
                'occurred_on' => $occurredOn,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'kind' => $kind,
                'direction' => $direction,
                'income_source' => $kind === TransactionKind::Income ? $incomeSource : null,
                'transfer_purpose' => $kind === TransactionKind::Transfer ? $transferPurpose : null,
                'description' => $description,
                'instrument_label' => $instrumentLabel,
                'instrument_last_four' => $instrumentLastFour,
                'category_id' => $kind->supportsCategory() ? $categoryId : null,
                'category_assignment_provenance' => $kind->supportsCategory() && $categoryId !== null
                    ? CategoryAssignmentProvenance::Owner
                    : null,
                'confirmed_at' => now(),
                'provisional_fields' => collect($provisionalFields)
                    ->map(fn (ReviewableTransactionField $field): string => $field->value)
                    ->unique()
                    ->values()
                    ->all(),
            ]);

            $transaction = $kind->supportsCategory() && ! $categorySpecified
                ? $this->applyMerchantRuleToTransaction->handle($transaction)
                : $transaction;
            if ($kind === TransactionKind::Spending) {
                app(MatchInstallments::class)->automatic($owner, [$transaction->id]);
            }

            return $transaction->refresh();
        });
    }
}
