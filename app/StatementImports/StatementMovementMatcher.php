<?php

namespace App\StatementImports;

use App\MerchantNormalizer;
use App\Models\Transaction;
use App\Models\User;
use App\StatementMovementClassification;
use App\StatementMovementMatchStatus;
use App\StatementMovementReviewReason;
use App\TransferPurpose;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** @phpstan-import-type RecordedTransaction from StatementMovementMatch */
final class StatementMovementMatcher
{
    public const DATE_PROXIMITY_DAYS = 3;

    public function __construct(private MerchantNormalizer $merchantNormalizer) {}

    public function match(User $owner, StatementImportPreview $preview): StatementImportPreview
    {
        $transactions = Transaction::query()
            ->whereBelongsTo($owner, 'owner')
            ->whereNull('voided_at')
            ->whereBetween('occurred_on', [
                $preview->periodStart->subDays(self::DATE_PROXIMITY_DAYS)->toDateString(),
                $preview->periodEnd->addDays(self::DATE_PROXIMITY_DAYS)->toDateString(),
            ])
            ->whereDoesntHave('statementMovement')
            ->with('debtEntry:transaction_id,kind')
            ->oldest('occurred_on')
            ->oldest('id')
            ->get([
                'id',
                'occurred_on',
                'amount_minor',
                'currency',
                'direction',
                'description',
                'instrument_label',
                'instrument_last_four',
                'kind',
                'transfer_purpose',
            ]);
        $matches = [];
        $candidateClaimCounts = [];

        foreach ($preview->movements as $movement) {
            $match = $this->matchMovement($preview, $movement, $transactions);
            $matches[] = $match;

            foreach ($match->candidates as $candidate) {
                if (! $candidate['evidence']['plausible']) {
                    continue;
                }

                $candidateClaimCounts[$candidate['id']] = ($candidateClaimCounts[$candidate['id']] ?? 0) + 1;
            }
        }

        $movements = [];

        foreach ($preview->movements as $index => $movement) {
            $match = $matches[$index];
            $hasCollision = collect($match->candidates)->contains(
                fn (array $candidate): bool => $candidate['evidence']['plausible']
                    && ($candidateClaimCounts[$candidate['id']] ?? 0) > 1,
            );

            if (! $hasCollision) {
                $movements[] = $movement->withMatch($match);

                continue;
            }

            $movements[] = $movement->withMatch(new StatementMovementMatch(
                status: StatementMovementMatchStatus::Ambiguous,
                transactionId: null,
                candidates: $match->candidates,
                evidence: [],
                reviewReason: StatementMovementReviewReason::MultipleMatches,
            ));
        }

        return new StatementImportPreview(
            financialStatementFormat: $preview->financialStatementFormat,
            parserVersion: $preview->parserVersion,
            fileHash: $preview->fileHash,
            periodStart: $preview->periodStart,
            periodEnd: $preview->periodEnd,
            instrumentLabel: $preview->instrumentLabel,
            instrumentLastFour: $preview->instrumentLastFour,
            movements: $movements,
            informationalValues: $preview->informationalValues,
            reconciliation: $preview->reconciliation,
            recordedTransactions: array_values($transactions->map($this->candidate(...))->all()),
        );
    }

    /** @param Collection<int, Transaction> $transactions */
    private function matchMovement(
        StatementImportPreview $preview,
        StatementImportPreviewMovement $movement,
        Collection $transactions,
    ): StatementMovementMatch {
        if ($movement->classification === StatementMovementClassification::NotAMovement) {
            return StatementMovementMatch::fresh();
        }

        $transactionKind = $movement->classification->transactionKind();
        $transferPurpose = $movement->classification->transferPurpose();
        $isCardPayment = $movement->classification === StatementMovementClassification::CardPayment;
        $movementKey = $this->merchantNormalizer->normalizeOrNull($movement->description);
        $candidates = $transactions->map(function (Transaction $transaction) use ($preview, $movement, $movementKey, $isCardPayment, $transactionKind, $transferPurpose): ?array {
            $transactionKey = $this->merchantNormalizer->normalizeOrNull($transaction->description);
            $descriptionMatches = $transactionKey !== null && $transactionKey === $movementKey;
            $lastFourMatches = $preview->instrumentLastFour !== null
                && $transaction->instrument_last_four !== null
                && hash_equals($preview->instrumentLastFour, $transaction->instrument_last_four);
            $labelMatches = $transaction->instrument_label !== null
                && $this->merchantNormalizer->normalize($transaction->instrument_label)
                    === $this->merchantNormalizer->normalize($preview->instrumentLabel);
            $dateDifference = $movement->occurredOn->startOfDay()->diffInDays(
                CarbonImmutable::parse($transaction->occurred_on->toDateString(), config('app.timezone')),
                absolute: true,
            );
            $amountMatches = (string) $transaction->amount_minor === $movement->amountMinor;
            $currencyMatches = $transaction->currency === $movement->currency;
            $directionMatches = $transaction->direction === $movement->direction;
            $cardCounterpart = $isCardPayment && $transaction->transfer_purpose === TransferPurpose::CardPayment && ! $directionMatches;
            $dateMatches = $dateDifference <= self::DATE_PROXIMITY_DAYS;
            $isPlausible = $amountMatches && $currencyMatches && ($directionMatches || $cardCounterpart) && $dateMatches;
            $sameIdentity = $dateMatches && $descriptionMatches && ($lastFourMatches || $labelMatches);

            if (! $isPlausible && ! $sameIdentity) {
                return null;
            }

            return [
                ...$this->candidate($transaction),
                'date_difference_days' => (int) $dateDifference,
                'evidence' => [
                    'amount' => $amountMatches,
                    'currency' => $currencyMatches,
                    'direction' => $directionMatches,
                    'date_proximity' => $dateMatches,
                    'instrument' => $lastFourMatches || $labelMatches,
                    'description' => $descriptionMatches,
                    'description_resemblance' => $this->descriptionsResemble($transactionKey, $movementKey),
                    'kind' => $transactionKind === null || $transaction->kind === $transactionKind,
                    'transfer_purpose' => $transferPurpose === null || $transaction->transfer_purpose === $transferPurpose,
                    'card_payment_counterpart' => $cardCounterpart,
                    'plausible' => $isPlausible,
                ],
            ];
        })->filter()->values()->all();

        if ($candidates === []) {
            return $transactionKind === null
                ? new StatementMovementMatch(
                    status: StatementMovementMatchStatus::Ambiguous,
                    transactionId: null,
                    candidates: [],
                    evidence: [],
                    reviewReason: StatementMovementReviewReason::LowConfidence,
                )
                : StatementMovementMatch::fresh();
        }

        if (collect($candidates)->contains(fn (array $candidate): bool => ! $candidate['evidence']['plausible'])) {
            return new StatementMovementMatch(
                status: StatementMovementMatchStatus::Ambiguous,
                transactionId: null,
                candidates: $candidates,
                evidence: [],
                reviewReason: StatementMovementReviewReason::ConflictingData,
            );
        }

        if (count($candidates) === 1
            && $candidates[0]['compatible_classifications'] !== []
            && $candidates[0]['date_difference_days'] === 0
            && $candidates[0]['evidence']['description_resemblance']) {
            return new StatementMovementMatch(
                status: StatementMovementMatchStatus::Matched,
                transactionId: $candidates[0]['id'],
                candidates: $candidates,
                evidence: [
                    ...$candidates[0]['evidence'],
                    'date_difference_days' => $candidates[0]['date_difference_days'],
                ],
            );
        }

        return new StatementMovementMatch(
            status: StatementMovementMatchStatus::Ambiguous,
            transactionId: null,
            candidates: $candidates,
            evidence: [],
            reviewReason: count($candidates) > 1
                ? StatementMovementReviewReason::MultipleMatches
                : StatementMovementReviewReason::LowConfidence,
        );
    }

    /** @return RecordedTransaction */
    private function candidate(Transaction $transaction): array
    {
        return [
            'id' => $transaction->id,
            'occurred_on' => $transaction->occurred_on->toDateString(),
            'amount_minor' => (string) $transaction->amount_minor,
            'currency' => $transaction->currency->value,
            'direction' => $transaction->direction->value,
            'description' => $transaction->description,
            'instrument_label' => $transaction->instrument_label,
            'instrument_last_four' => $transaction->instrument_last_four,
            'kind' => $transaction->kind->value,
            'transfer_purpose' => $transaction->transfer_purpose?->value,
            'debt_entry_kind' => $transaction->debtEntry?->kind->value,
            'compatible_classifications' => array_values(array_map(
                fn (StatementMovementClassification $classification): string => $classification->value,
                array_filter(
                    StatementMovementClassification::cases(),
                    fn (StatementMovementClassification $classification): bool => $classification->isCompatibleWith(
                        $transaction->kind,
                        $transaction->transfer_purpose,
                    ),
                ),
            )),
        ];
    }

    private function descriptionsResemble(?string $leftKey, ?string $rightKey): bool
    {
        if ($leftKey === null || $rightKey === null) {
            return false;
        }

        $left = Str::transliterate($leftKey);
        $right = Str::transliterate($rightKey);

        if ($left === $right) {
            return true;
        }

        $genericWords = ['payment', 'payments', 'purchase', 'purchases', 'transfer', 'transferencia', 'pago', 'pagos', 'compra', 'compras', 'pos', 'bcp', 'the', 'from'];
        $isMerchantWord = fn (string $word): bool => strlen($word) >= 3
            && ! ctype_digit($word)
            && ! in_array($word, $genericWords, true);
        $leftWords = array_unique(array_filter(explode(' ', $left), $isMerchantWord));
        $rightWords = array_unique(array_filter(explode(' ', $right), $isMerchantWord));
        $wordCount = min(count($leftWords), count($rightWords));

        if ($wordCount > 0 && count(array_intersect($leftWords, $rightWords)) / $wordCount >= 0.5) {
            return true;
        }

        $leftName = implode(' ', $leftWords);
        $rightName = implode(' ', $rightWords);
        similar_text($leftName, $rightName, $similarity);

        return min(strlen($leftName), strlen($rightName)) >= 4 && $similarity >= 80;
    }
}
