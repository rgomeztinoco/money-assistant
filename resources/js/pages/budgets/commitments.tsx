import { Link } from '@inertiajs/react';
import { formatContextualDate } from '@/lib/date-presentation';
import { formatMinorUnits } from '@/lib/format-minor-units';
import { show } from '@/routes/debts';
import { index } from '@/routes/yearly_payments';
import type { Currency } from '@/types';
import { PlanningList } from './planning-list';

export type Commitment = {
    plan_id: number;
    unpaid_at_close?: boolean;
    outside?: boolean;
    debt_id: number | null;
    name: string;
    due_on: string;
    date: string;
    status: 'reserved' | 'overdue' | 'paid';
    installment: number | null;
    count: number | null;
    amount_minor: string;
    expected_minor: string;
};

export type EditorMonths = Record<
    number,
    Record<
        string,
        { closed: boolean; actual_minor: string; commitments: Commitment[] }
    >
>;

export function Commitments({
    items,
    currency,
}: {
    items: Commitment[];
    currency: Currency;
}) {
    if (!items.length) {
        return null;
    }

    const ordered = items.toSorted(
        (a, b) =>
            Number(a.status === 'paid') - Number(b.status === 'paid') ||
            a.due_on.localeCompare(b.due_on),
    );

    return (
        <div className="grid min-w-0 gap-2">
            <h3 className="text-sm font-medium">Recurring payments</h3>
            <PlanningList
                items={ordered}
                label="payments"
                searchText={(item) => item.name}
            >
                {(page) => (
                    <ul className="divide-y text-sm">
                        {page.map((item, i) => (
                            <li
                                key={i}
                                className="flex items-center justify-between gap-2 py-2"
                            >
                                <div className="min-w-0">
                                    <Link
                                        href={index.url({
                                            query: { plan: item.plan_id },
                                        })}
                                        className="font-medium wrap-anywhere underline-offset-4 hover:underline"
                                    >
                                        {item.name}
                                    </Link>
                                    <div className="type-meta text-muted-foreground">
                                        {item.installment && item.count
                                            ? item.installment +
                                              ' of ' +
                                              item.count +
                                              ' · '
                                            : ''}
                                        Due {formatContextualDate(item.due_on)}
                                        {item.outside && ' · Outside budget'}
                                        {item.debt_id && (
                                            <>
                                                {' '}
                                                ·{' '}
                                                <Link
                                                    href={show.url(
                                                        item.debt_id,
                                                    )}
                                                    className="underline underline-offset-2"
                                                >
                                                    View debt
                                                </Link>
                                            </>
                                        )}
                                        {item.status === 'paid' &&
                                            (item.date > item.due_on
                                                ? ' · Paid late '
                                                : ' · Paid ') +
                                                formatContextualDate(item.date)}
                                    </div>
                                </div>
                                <div className="text-right whitespace-nowrap tabular-nums">
                                    {formatMinorUnits(
                                        item.amount_minor,
                                        currency,
                                    )}
                                    {item.status === 'paid' &&
                                        item.expected_minor !==
                                            item.amount_minor && (
                                            <div className="type-meta">
                                                Expected{' '}
                                                {formatMinorUnits(
                                                    item.expected_minor,
                                                    currency,
                                                )}
                                            </div>
                                        )}
                                    {item.status !== 'paid' && (
                                        <div
                                            className={
                                                item.status === 'overdue'
                                                    ? 'text-xs text-destructive'
                                                    : 'type-meta text-muted-foreground'
                                            }
                                        >
                                            {item.status === 'overdue'
                                                ? 'Overdue'
                                                : item.unpaid_at_close
                                                  ? 'Unpaid at close'
                                                  : 'Reserved'}
                                        </div>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </PlanningList>
        </div>
    );
}
