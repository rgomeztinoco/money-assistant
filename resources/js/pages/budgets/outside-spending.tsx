import { Link } from '@inertiajs/react';
import { ChevronRight, ChevronDown, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    formatContextualDate,
    formatReportingPeriod,
} from '@/lib/date-presentation';
import { formatMinorUnits } from '@/lib/format-minor-units';
import { reportingQuery, reportingSelection } from '@/lib/reporting-query';
import { index } from '@/routes/breakdown';
import { index as budgetsIndex } from '@/routes/budgets';
import type { Currency, ReportingPeriod } from '@/types';
import { BudgetHistory } from './budget-history';
import { PlanningList } from './planning-list';
import type { CategoryReport } from './index';

export type SpendingTotals = {
    outside_minor: string;
    uncategorized_minor: string;
    outside_overdue_minor: string;
    total_minor: string;
    financed_minor: string;
    installments_minor: string;
    net_spending_minor: string;
};
export type OutsideCategory = {
    category_id: number;
    path: string;
    amount_minor: string;
    history: CategoryReport['history'];
    transactions: {
        date: string;
        description: string;
        amount_minor: string;
        installment: boolean;
    }[];
};

export function SpendingSummary({
    amounts,
    currency,
    period,
    onOutside,
}: {
    amounts: SpendingTotals;
    currency: Currency;
    period: ReportingPeriod;
    onOutside?: () => void;
}) {
    const money = (value: string) => formatMinorUnits(value, currency);
    const query = reportingQuery(currency, reportingSelection(period));
    const row =
        'flex w-full items-center justify-between gap-2 rounded-md py-1 text-sm hover:underline';
    const outside = (
        <>
            <span>Outside budget</span>
            <span className="flex items-center gap-1 font-medium">
                {money(amounts.outside_minor)}{' '}
                <ChevronRight className="size-4" />
            </span>
        </>
    );
    const total = (
        <span className="flex flex-1 justify-between gap-2 font-semibold">
            <span>Total spending</span>
            {money(amounts.total_minor)}
        </span>
    );

    if (
        !onOutside &&
        amounts.outside_minor === '0' &&
        amounts.uncategorized_minor === '0' &&
        amounts.outside_overdue_minor === '0'
    ) {
        return null;
    }

    return (
        <div className="grid gap-1 border-t pt-2 text-sm tabular-nums">
            {amounts.outside_minor !== '0' &&
                (onOutside ? (
                    <button
                        type="button"
                        data-test="outside-spending"
                        className={row}
                        onClick={onOutside}
                    >
                        {outside}
                    </button>
                ) : (
                    <Link
                        data-test="outside-spending"
                        className={row}
                        href={budgetsIndex({
                            query: { ...query, view: 'outside' },
                        })}
                    >
                        {outside}
                    </Link>
                ))}
            {amounts.uncategorized_minor !== '0' && (
                <Link
                    className={row}
                    aria-label="View in Breakdown · Uncategorized"
                    href={index({
                        query: { ...query, category: 'uncategorized' },
                    })}
                >
                    <span>Uncategorized</span>
                    <span className="flex items-center gap-1 font-medium">
                        {money(amounts.uncategorized_minor)}{' '}
                        <ChevronRight className="size-4" />
                    </span>
                </Link>
            )}
            {onOutside &&
                (amounts.net_spending_minor === amounts.total_minor ? (
                    total
                ) : (
                    <Collapsible>
                        <CollapsibleTrigger className="group flex w-full items-center gap-1 text-left">
                            {total}
                            <ChevronDown className="size-4 group-data-[state=open]:rotate-180" />
                        </CollapsibleTrigger>
                        <CollapsibleContent>
                            <dl className="mt-2 grid grid-cols-[1fr_auto] gap-1 rounded-md bg-muted p-3 text-right [&_dt]:text-left">
                                <dt>Net spending in Breakdown</dt>
                                <dd>{money(amounts.net_spending_minor)}</dd>
                                <dt>Financed purchases</dt>
                                <dd>− {money(amounts.financed_minor)}</dd>
                                <dt>Installments</dt>
                                <dd>+ {money(amounts.installments_minor)}</dd>
                            </dl>
                        </CollapsibleContent>
                    </Collapsible>
                ))}
            {amounts.outside_overdue_minor !== '0' && (
                <p className="type-meta">
                    Overdue outside budget ·{' '}
                    {money(amounts.outside_overdue_minor)}
                </p>
            )}
        </div>
    );
}

export function OutsideList({
    items,
    currency,
    selected,
    onSelect,
    onAdd,
    options,
}: {
    items: OutsideCategory[];
    currency: Currency;
    selected?: OutsideCategory;
    onSelect: (id: number) => void;
    onAdd: (item: OutsideCategory) => void;
    options: { id: number }[];
}) {
    return (
        <div className="min-h-0 overflow-auto p-4">
            {!items.length ? (
                <p className="type-subtitle">
                    No outside spending this period.
                </p>
            ) : (
                <PlanningList
                    items={items}
                    label="categories"
                    searchText={(item) => item.path}
                >
                    {(page) => (
                        <ul
                            className="divide-y"
                            aria-label="Spending by category"
                        >
                            {page.map((item) => (
                                <li
                                    key={item.category_id}
                                    className="flex items-center gap-2 py-1"
                                >
                                    <Button
                                        variant={
                                            selected === item
                                                ? 'secondary'
                                                : 'ghost'
                                        }
                                        className="h-auto min-w-0 flex-1 justify-between py-3 text-left whitespace-normal"
                                        aria-pressed={selected === item}
                                        aria-label={
                                            'Show outside spending for ' +
                                            item.path
                                        }
                                        onClick={() =>
                                            onSelect(item.category_id)
                                        }
                                    >
                                        <span className="wrap-anywhere">
                                            {item.path}
                                        </span>
                                        <span className="shrink-0 tabular-nums">
                                            {formatMinorUnits(
                                                item.amount_minor,
                                                currency,
                                            )}
                                        </span>
                                    </Button>
                                    {options.some(
                                        (o) => o.id === item.category_id,
                                    ) && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            aria-label={
                                                'Set limit for ' + item.path
                                            }
                                            onClick={() => onAdd(item)}
                                        >
                                            Set limit
                                        </Button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </PlanningList>
            )}
        </div>
    );
}

export function OutsideDetails({
    selected,
    history,
    amount,
    currency,
    period,
    onClear,
}: {
    selected?: OutsideCategory;
    history: CategoryReport['history'];
    amount: string;
    currency: Currency;
    period: ReportingPeriod;
    onClear: () => void;
}) {
    return (
        <Card
            className="min-h-0 gap-3 overflow-hidden p-5 xl:h-full"
            data-test="outside-details"
        >
            <div className="flex justify-between gap-2">
                <div>
                    <h2 className="type-section-title wrap-anywhere">
                        {selected?.path ?? 'Outside budget'}
                    </h2>
                    <p className="type-subtitle">
                        {formatReportingPeriod(period)}
                    </p>
                </div>
                {selected && (
                    <Button
                        variant="ghost"
                        size="icon"
                        aria-label="Show all outside spending"
                        onClick={onClear}
                    >
                        <X />
                    </Button>
                )}
            </div>
            <p className="text-2xl font-semibold tabular-nums">
                {formatMinorUnits(selected?.amount_minor ?? amount, currency)}{' '}
                spent
            </p>
            <div className="flex min-h-0 flex-1 flex-col gap-3 overflow-y-auto">
                {selected && (
                    <div className="grid gap-2 border-t pt-3">
                        <div className="flex items-center justify-between gap-2">
                            <h3 className="type-section-title">Transactions</h3>
                            <Link
                                className="text-sm hover:underline"
                                href={index({
                                    query: {
                                        ...reportingQuery(
                                            currency,
                                            reportingSelection(period),
                                        ),
                                        category:
                                            'direct:' + selected.category_id,
                                    },
                                })}
                            >
                                View in Breakdown
                            </Link>
                        </div>
                        <BudgetTransactions
                            key={selected.category_id}
                            items={selected.transactions}
                            currency={currency}
                        />
                    </div>
                )}
                <BudgetHistory
                    amounts={selected ?? { history }}
                    period={period}
                    currency={currency}
                    outside
                />
            </div>
        </Card>
    );
}

export function BudgetTransactions({
    items,
    currency,
}: {
    items: OutsideCategory['transactions'];
    currency: Currency;
}) {
    return (
        <PlanningList
            items={items}
            label="transactions"
            searchText={(t) => t.description}
        >
            {(page) => (
                <ul className="divide-y text-sm">
                    {page.map((t, i) => (
                        <li
                            key={i}
                            className="flex items-center justify-between gap-2 py-2"
                        >
                            <div className="min-w-0 wrap-anywhere">
                                {t.description}
                                <p className="type-meta">
                                    {formatContextualDate(t.date)}
                                    {t.installment && ' · Installment'}
                                </p>
                            </div>
                            <span className="shrink-0 font-medium tabular-nums">
                                {formatMinorUnits(t.amount_minor, currency)}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </PlanningList>
    );
}
