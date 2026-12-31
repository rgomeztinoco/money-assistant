import { Link } from '@inertiajs/react';
import { formatContextualDate } from '@/lib/date-presentation';
import { formatMinorUnits } from '@/lib/format-minor-units';
import { show } from '@/routes/debts';
import { index } from '@/routes/yearly_payments';
import type { Currency } from '@/types';

export type Commitment = {
    plan_id: number;
    debt_id: number | null;
    name: string;
    due_on: string;
    date: string;
    status: 'reserved' | 'overdue' | 'paid';
    installment: number | null;
    count: number | null;
    amount_minor: string;
};

export type EditorMonths = Record<
    number,
    Record<string, { actual_minor: string; commitments: Commitment[] }>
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

    return (
        <div className="grid gap-2">
            <h3 className="text-sm font-medium">Recurring payments</h3>
            <ul className="max-h-44 divide-y overflow-y-auto text-sm">
                {items.map((item, i) => (
                    <li
                        key={i}
                        className="flex items-center justify-between gap-2 py-2"
                    >
                        <div className="min-w-0">
                            <Link
                                href={
                                    item.debt_id
                                        ? show.url(item.debt_id)
                                        : index.url({
                                              query: { plan: item.plan_id },
                                          })
                                }
                                className="font-medium underline-offset-4 hover:underline"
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
                                {item.status === 'paid' &&
                                    ' · Paid ' +
                                        formatContextualDate(item.date)}
                            </div>
                        </div>
                        <div className="text-right whitespace-nowrap tabular-nums">
                            {formatMinorUnits(item.amount_minor, currency)}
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
                                        : 'Reserved'}
                                </div>
                            )}
                        </div>
                    </li>
                ))}
            </ul>
        </div>
    );
}
