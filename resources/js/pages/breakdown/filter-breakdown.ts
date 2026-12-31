import type { Currency } from '@/types';
import type {
    BreakdownProps,
    BreakdownTransaction,
    CurrencyAmounts,
} from './types';

function normalizeMerchant(description: string): string {
    const merchantKey = description
        .normalize('NFKC')
        .toLowerCase()
        .replace(/\p{P}+/gu, ' ')
        .replace(/\s+/gu, ' ')
        .trim();

    return merchantKey || description;
}

function hasSpendingContribution(transaction: BreakdownTransaction): boolean {
    return Object.keys(transaction.category_amounts_minor).length > 0;
}

function income(transaction: BreakdownTransaction): bigint {
    return BigInt(transaction.income_minor);
}

function matchesFocus(
    transaction: BreakdownTransaction,
    focus: BreakdownProps['filters']['focus'],
): boolean {
    return (
        focus === null ||
        (focus === 'net_spending' && hasSpendingContribution(transaction)) ||
        (focus === 'income' && income(transaction) > 0n) ||
        (focus === 'savings' &&
            transaction.kind === 'transfer' &&
            transaction.transfer_purpose === 'savings')
    );
}

function amounts(
    transactions: BreakdownTransaction[],
    contribution: (transaction: BreakdownTransaction) => bigint,
): CurrencyAmounts {
    const totals = { PEN: 0n, USD: 0n };

    for (const transaction of transactions) {
        totals[transaction.currency] += contribution(transaction);
    }

    return { PEN: totals.PEN.toString(), USD: totals.USD.toString() };
}

export function filterBreakdown(props: BreakdownProps): BreakdownProps {
    const { filters } = props;
    const category = filters.category;

    if (
        category === null &&
        filters.day === null &&
        filters.focus === null &&
        filters.merchant === null &&
        !filters.attention
    ) {
        return props;
    }

    function netSpending(transaction: BreakdownTransaction): bigint {
        return BigInt(
            category === null
                ? transaction.net_spending_minor
                : transaction.category_amounts_minor[category],
        );
    }

    const attentionIds = new Set(props.attention_transaction_ids);
    const transactions = props.transaction_days.flatMap(
        (day) => day.transactions,
    );
    const categoryTransactions = transactions.filter(
        (transaction) =>
            category === null ||
            Object.hasOwn(transaction.category_amounts_minor, category),
    );
    const merchantTransactions = categoryTransactions.filter(
        (transaction) =>
            (filters.day === null || transaction.occurred_on === filters.day) &&
            matchesFocus(transaction, filters.focus) &&
            (!filters.attention || attentionIds.has(transaction.id)),
    );
    const merchantKey =
        filters.merchant === null ? null : normalizeMerchant(filters.merchant);
    const detailTransactions = new Set(
        merchantTransactions
            .filter(
                (transaction) =>
                    merchantKey === null ||
                    normalizeMerchant(transaction.description) === merchantKey,
            )
            .map((transaction) => transaction.id),
    );
    const merchants = new Map<
        string,
        {
            name: string;
            amount: Record<Currency, bigint>;
            transaction_count: number;
        }
    >();

    for (const transaction of merchantTransactions) {
        if (!hasSpendingContribution(transaction)) {
            continue;
        }

        const key = normalizeMerchant(transaction.description);
        const merchant = merchants.get(key) ?? {
            name: transaction.description,
            amount: { PEN: 0n, USD: 0n },
            transaction_count: 0,
        };
        merchant.amount[transaction.currency] += netSpending(transaction);
        merchant.transaction_count++;
        merchants.set(key, merchant);
    }

    return {
        ...props,
        category_groups:
            filters.day === null
                ? props.category_groups
                : (props.category_groups_by_day[filters.day] ?? []),
        days: props.days.map((bucket) => {
            const bucketTransactions = categoryTransactions.filter(
                (transaction) =>
                    transaction.occurred_on >= bucket.date &&
                    transaction.occurred_on <= bucket.date_to,
            );

            return {
                ...bucket,
                net_spending_minor: amounts(bucketTransactions, netSpending),
                transaction_count: bucketTransactions.length,
            };
        }),
        merchants: Array.from(merchants.values())
            .map((merchant) => ({
                name: merchant.name,
                amount_minor: {
                    PEN: merchant.amount.PEN.toString(),
                    USD: merchant.amount.USD.toString(),
                },
                transaction_count: merchant.transaction_count,
            }))
            .sort(
                (left, right) =>
                    right.transaction_count - left.transaction_count,
            ),
        transaction_days: props.transaction_days
            .map((day) => {
                const selected = day.transactions.filter((transaction) =>
                    detailTransactions.has(transaction.id),
                );

                return {
                    ...day,
                    transactions: selected,
                    net_spending_minor: amounts(selected, netSpending),
                    income_minor: amounts(selected, income),
                    moved_to_savings_minor: amounts(selected, (transaction) =>
                        transaction.kind === 'transfer' &&
                        transaction.transfer_purpose === 'savings'
                            ? BigInt(transaction.amount_minor) *
                              (transaction.direction === 'credit' ? -1n : 1n)
                            : 0n,
                    ),
                };
            })
            .filter((day) => day.transactions.length > 0),
    };
}
