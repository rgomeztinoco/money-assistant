<?php

namespace App\Actions\StatementImports;

use App\DebtEntryKind;
use App\ExactInteger;
use App\Models\StatementImport;
use App\Models\StatementMovement;
use App\Models\User;
use App\MovementDirection;
use App\TransferPurpose;

final class ReadStatementImport
{
    /** @return array<string, mixed> */
    public function handle(User $owner, StatementImport $statementImport): array
    {
        $statementImport = StatementImport::query()
            ->whereBelongsTo($owner, 'owner')
            ->whereKey($statementImport->getKey())
            ->select([
                'id',
                'user_id',
                'financial_statement_format',
                'parser_version',
                'period_start',
                'period_end',
                'instrument_label',
                'instrument_last_four',
                'reconciliation_values',
                'excluded_values',
                'confirmed_at',
            ])
            ->with([
                'movements' => fn ($query) => $query
                    ->select([
                        'id',
                        'statement_import_id',
                        'transaction_id',
                        'position',
                        'occurred_on',
                        'amount_minor',
                        'currency',
                        'direction',
                        'classification',
                        'description',
                        'resolution',
                        'source_metadata',
                        'match_evidence',
                    ])
                    ->with([
                        'transaction:id,amount_minor,currency,direction,kind,income_source,transfer_purpose,voided_at,category_id',
                        'transaction.category:id,name',
                        'transaction.debtEntry.debt',
                        'transaction.cardRepayments:id,card_payment_id,amount_minor',
                    ])
                    ->orderBy('position'),
            ])
            ->firstOrFail();

        return [
            'id' => $statementImport->id,
            'financial_statement_format' => $statementImport->financial_statement_format->value,
            'parser_version' => $statementImport->parser_version,
            'period_start' => $statementImport->period_start->toDateString(),
            'period_end' => $statementImport->period_end->toDateString(),
            'instrument_label' => $statementImport->instrument_label,
            'instrument_last_four' => $statementImport->instrument_last_four,
            'movement_count' => $statementImport->movements->count(),
            'confirmed_at' => $statementImport->confirmed_at->toIso8601String(),
            'reconciliation' => $statementImport->reconciliation_values,
            'excluded_values' => $statementImport->excluded_values,
            'summary' => $this->summary($statementImport),
            'movements' => $statementImport->movements
                ->map(fn (StatementMovement $movement): array => [
                    'id' => $movement->id,
                    'position' => $movement->position,
                    'occurred_on' => $movement->occurred_on->toDateString(),
                    'amount_minor' => (string) $movement->amount_minor,
                    'currency' => $movement->currency->value,
                    'direction' => $movement->direction->value,
                    'classification' => $movement->classification->value,
                    'description' => $movement->description,
                    'resolution' => $movement->resolution->value,
                    'source_metadata' => $movement->source_metadata,
                    'match_evidence' => $movement->match_evidence,
                    'transaction' => $movement->transaction === null ? null : [
                        'id' => $movement->transaction->id,
                        'kind' => $movement->transaction->kind->value,
                        'debt_allocation' => $movement->transaction->debtAllocation(),
                        'income_source' => $movement->transaction->effectiveIncomeSource()?->value,
                        'transfer_purpose' => $movement->transaction->transfer_purpose?->value,
                        'voided_at' => $movement->transaction->voided_at?->toIso8601String(),
                        'category' => $movement->transaction->category === null ? null : [
                            'id' => $movement->transaction->category->id,
                            'name' => $movement->transaction->category->name,
                        ],
                    ],
                ])
                ->all(),
        ];
    }

    /** @return array<string, array<string, string>> */
    private function summary(StatementImport $statementImport): array
    {
        $summary = [];

        foreach (['PEN', 'USD'] as $currency) {
            $summary[$currency] = [
                'spending_minor' => '0',
                'refunds_minor' => '0',
                'income_minor' => '0',
                'transfers_in_minor' => '0',
                'transfers_out_minor' => '0',
                'savings_deposits_minor' => '0',
                'savings_withdrawals_minor' => '0',
                'net_savings_minor' => '0',
                'debt_payments_made_minor' => '0',
                'debt_payments_received_minor' => '0',
            ];
        }

        foreach ($statementImport->movements as $movement) {
            $currency = $movement->currency->value;
            $amount = ExactInteger::from($movement->amount_minor);
            $key = $movement->classification->summaryKey($movement->direction);
            $transaction = $movement->transaction;
            if ($transaction?->debtEntry !== null) {
                if ($transaction->voided_at !== null) {
                    continue;
                }
                $currency = $transaction->currency->value;
                $amount = ExactInteger::from($transaction->amount_minor);
                $summary[$currency]['spending_minor'] = ExactInteger::from($summary[$currency]['spending_minor'])->add($transaction->netSpendingAmount())->value();
                $summary[$currency]['income_minor'] = ExactInteger::from($summary[$currency]['income_minor'])->add($transaction->incomeAmount())->value();
                $key = $transaction->debtEntry->kind === DebtEntryKind::Repayment
                    ? ($transaction->direction === MovementDirection::Debit ? 'debt_payments_made_minor' : 'debt_payments_received_minor')
                    : null;
            } elseif ($transaction?->transfer_purpose === TransferPurpose::CardPayment && $transaction->voided_at === null) {
                $key = 'debt_payments_made_minor';
                $amount = ExactInteger::from(0);
                foreach ($transaction->cardRepayments as $repayment) {
                    $amount = $amount->add(ExactInteger::from($repayment->amount_minor));
                }
            }

            if ($key !== null) {
                $summary[$currency][$key] = ExactInteger::from($summary[$currency][$key])
                    ->add($amount)
                    ->value();
            }
        }

        foreach (['PEN', 'USD'] as $currency) {
            $summary[$currency]['net_savings_minor'] = ExactInteger::from($summary[$currency]['savings_deposits_minor'])
                ->subtract(ExactInteger::from($summary[$currency]['savings_withdrawals_minor']))
                ->value();
        }

        return $summary;
    }
}
