import { formatFullDate } from '@/lib/date-presentation';
import type {
    StatementConfirmationMovement,
    StatementMatchCandidate,
    StatementPreviewMovement,
} from '@/types';

export function matchingTransactions(
    records: StatementMatchCandidate[],
    movement: StatementConfirmationMovement,
    source: StatementPreviewMovement,
): StatementMatchCandidate[] {
    if (movement.classification === 'not_a_movement') {
        return [];
    }

    const date = Date.parse(movement.occurred_on);

    return records.filter(
        (candidate) =>
            candidate.compatible_classifications.length > 0 &&
            candidate.amount_minor === movement.amount_minor &&
            candidate.currency === movement.currency &&
            (candidate.direction === source.direction ||
                (movement.classification === 'card_payment' &&
                    candidate.transfer_purpose === 'card_payment')) &&
            Math.abs(Date.parse(candidate.occurred_on) - date) <=
                3 * 86_400_000,
    );
}

export function matchHint(candidates: StatementMatchCandidate[]): string {
    if (candidates.length !== 1) {
        return candidates.length ? `${candidates.length} possible matches` : '';
    }

    const [candidate] = candidates;

    switch (candidate.kind) {
        case 'debt':
            if (candidate.debt_entry_kind === 'funding') {
                return 'Possible debt funding';
            }

            return candidate.direction === 'credit'
                ? 'Possible debt collection'
                : 'Possible debt payment';
        case 'transfer':
            return candidate.transfer_purpose === 'card_payment'
                ? 'Possible card payment'
                : 'Possible transfer';
        case 'refund':
            return 'Possible refund';
        case 'income':
            return 'Possible income';
        case 'spending':
            return 'Possible spending match';
    }
}

export function candidateLabel(
    candidate: StatementMatchCandidate,
    candidates: StatementMatchCandidate[],
): string {
    const duplicates = candidates.filter(
        (other) =>
            other.id !== candidate.id &&
            other.description === candidate.description,
    );

    if (duplicates.length === 0) {
        return candidate.description;
    }

    const detail = duplicates.some(
        (other) => other.occurred_on === candidate.occurred_on,
    )
        ? `#${candidate.id}`
        : formatFullDate(candidate.occurred_on);

    return `${candidate.description} · ${detail}`;
}
