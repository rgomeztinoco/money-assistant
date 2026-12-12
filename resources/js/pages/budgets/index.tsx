import { Progress } from '@base-ui/react/progress';
import { Head, Link } from '@inertiajs/react';
import { addMonths, format, parseISO } from 'date-fns';
import { ChevronLeft, ChevronRight, Pencil, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import type { CategoryPickerOption } from '@/components/category-picker';
import { CurrencyFilter } from '@/components/currency-filter';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import {
    Empty,
    EmptyDescription,
    EmptyHeader,
    EmptyTitle,
} from '@/components/ui/empty';
import { formatMinorUnits } from '@/lib/format-minor-units';
import { cn } from '@/lib/utils';
import { index as budgetsIndex } from '@/routes/budgets';
import { index as categoriesIndex } from '@/routes/categories';
import type { Currency } from '@/types';
import { BudgetEditor, RemoveBudgetDialog } from './budget-editor';

export type Budget = {
    id: number;
    category: { path: string; archived: boolean };
    limit_minor: string;
    actual_minor: string;
    remaining_minor: string;
    weekly_actuals_minor: string[];
};

type Week = { date_from: string; date_to: string };

type BudgetsProps = {
    month: string;
    current_month: string;
    currency: Currency;
    weeks: Week[];
    budgets: Budget[];
    category_options: CategoryPickerOption[];
};

function formatWeek(week: Week): string {
    const end = format(parseISO(week.date_to), 'd MMM');

    return week.date_from === week.date_to
        ? end
        : `${format(parseISO(week.date_from), 'd')}–${end}`;
}

function BudgetProgress({
    budget,
    currency,
    weeks,
    onEdit,
    onRemove,
}: {
    budget: Budget;
    currency: Currency;
    weeks: Week[];
    onEdit: () => void;
    onRemove: () => void;
}) {
    const actual = BigInt(budget.actual_minor);
    const limit = BigInt(budget.limit_minor);
    const overLimit = actual > limit;
    const percentSpent = Number((actual * 1000n) / limit) / 10;
    const monthlyAmounts = [
        { label: 'Limit', amount: budget.limit_minor },
        { label: 'Net spent', amount: budget.actual_minor },
        { label: 'Remaining', amount: budget.remaining_minor },
    ];

    return (
        <li className="px-4 py-4 sm:px-5" data-test="budget-row">
            <div className="mb-3 flex items-center justify-between gap-2">
                <div className="flex min-w-0 flex-wrap items-center gap-2">
                    <h2 className="type-section-title wrap-anywhere">
                        {budget.category.path}
                    </h2>
                    {budget.category.archived && (
                        <Badge variant="outline">Archived</Badge>
                    )}
                </div>
                <div className="flex shrink-0 items-center gap-1">
                    <Button
                        type="button"
                        size="icon"
                        className="size-8"
                        variant="ghost"
                        aria-label={`Edit limit for ${budget.category.path}`}
                        title="Edit limit"
                        onClick={onEdit}
                    >
                        <Pencil />
                    </Button>
                    <Button
                        type="button"
                        size="icon"
                        className="size-8"
                        variant="ghost"
                        aria-label={`Remove limit for ${budget.category.path}`}
                        title="Remove limit"
                        onClick={onRemove}
                    >
                        <Trash2 />
                    </Button>
                </div>
            </div>

            <div className="grid gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)] xl:gap-6">
                <section aria-label="Monthly progress" className="min-w-0">
                    <h3 className="type-body font-medium">Monthly progress</h3>
                    <dl className="mt-2 grid grid-cols-3 gap-3">
                        {monthlyAmounts.map(({ label, amount }) => (
                            <div key={label} className="min-w-0">
                                <dt className="type-meta">{label}</dt>
                                <dd
                                    className={cn(
                                        'type-body font-semibold wrap-anywhere tabular-nums',
                                        label === 'Remaining' &&
                                            overLimit &&
                                            'text-destructive',
                                    )}
                                >
                                    {formatMinorUnits(amount, currency)}
                                </dd>
                            </div>
                        ))}
                    </dl>
                    <Progress.Root
                        value={percentSpent}
                        aria-label={`Monthly limit used for ${budget.category.path}`}
                        aria-valuetext={`${formatMinorUnits(budget.actual_minor, currency)} of ${formatMinorUnits(budget.limit_minor, currency)}`}
                        className="mt-3"
                    >
                        <Progress.Track className="h-1.5 overflow-hidden rounded-full bg-muted">
                            <Progress.Indicator
                                className={cn(
                                    'rounded-full bg-primary',
                                    overLimit && 'bg-destructive',
                                )}
                            />
                        </Progress.Track>
                    </Progress.Root>
                </section>

                <section
                    aria-label="Weekly net spending"
                    className="min-w-0 border-t pt-3 xl:border-t-0 xl:border-l xl:pt-0 xl:pl-6"
                >
                    <h3 className="type-body font-medium">
                        Weekly net spending
                    </h3>
                    <dl className="mt-2 grid grid-cols-2 gap-x-3 gap-y-2 sm:grid-cols-3 lg:grid-cols-6 xl:grid-cols-3">
                        {weeks.map((week, index) => (
                            <div key={week.date_from} className="min-w-0">
                                <dt className="type-meta">
                                    {formatWeek(week)}
                                </dt>
                                <dd className="type-body wrap-anywhere tabular-nums">
                                    {formatMinorUnits(
                                        budget.weekly_actuals_minor[index],
                                        currency,
                                    )}
                                </dd>
                            </div>
                        ))}
                    </dl>
                </section>
            </div>
        </li>
    );
}

export default function Budgets({
    month,
    current_month,
    currency,
    weeks,
    budgets,
    category_options,
}: BudgetsProps) {
    const [editing, setEditing] = useState<Budget | 'new' | null>(null);
    const [removing, setRemoving] = useState<Budget | null>(null);
    const selectedMonth = parseISO(`${month}-01`);
    const monthLabel = format(selectedMonth, 'MMMM yyyy');
    const monthHref = (month: string) =>
        budgetsIndex.url({ query: { month, currency } });

    return (
        <>
            <Head title="Budgets" />
            <main className="flex min-h-0 flex-1 flex-col gap-4 p-4 md:p-6 xl:overflow-hidden">
                <div className="flex shrink-0 flex-wrap items-center justify-between gap-x-4 gap-y-3">
                    <div className="flex flex-wrap items-center gap-2">
                        <div className="flex items-center gap-1">
                            {month > '0001-01' && (
                                <Button
                                    asChild
                                    variant="ghost"
                                    size="icon"
                                    className="size-8"
                                >
                                    <Link
                                        href={monthHref(
                                            format(
                                                addMonths(selectedMonth, -1),
                                                'yyyy-MM',
                                            ),
                                        )}
                                        aria-label="Previous month"
                                    >
                                        <ChevronLeft />
                                    </Link>
                                </Button>
                            )}
                            <h1 className="min-w-32 text-center type-section-title tabular-nums">
                                {monthLabel}
                            </h1>
                            {month < '9999-12' && (
                                <Button
                                    asChild
                                    variant="ghost"
                                    size="icon"
                                    className="size-8"
                                >
                                    <Link
                                        href={monthHref(
                                            format(
                                                addMonths(selectedMonth, 1),
                                                'yyyy-MM',
                                            ),
                                        )}
                                        aria-label="Next month"
                                    >
                                        <ChevronRight />
                                    </Link>
                                </Button>
                            )}
                        </div>
                        {month !== current_month && (
                            <Button asChild size="sm" variant="outline">
                                <Link href={monthHref(current_month)}>
                                    This month
                                </Link>
                            </Button>
                        )}
                    </div>
                    <div className="flex flex-wrap items-center gap-2 sm:gap-4">
                        <CurrencyFilter
                            value={currency}
                            options={[
                                { value: 'PEN', label: 'PEN' },
                                { value: 'USD', label: 'USD' },
                            ]}
                            href={(nextCurrency) =>
                                budgetsIndex.url({
                                    query: { month, currency: nextCurrency },
                                })
                            }
                        />
                        <Button
                            size="sm"
                            disabled={category_options.length === 0}
                            onClick={() => setEditing('new')}
                        >
                            <Plus /> Add limit
                        </Button>
                    </div>
                </div>

                <Card className="min-h-0 gap-0 py-0 xl:overflow-auto">
                    {budgets.length > 0 ? (
                        <ul className="divide-y" aria-label="Category budgets">
                            {budgets.map((budget) => (
                                <BudgetProgress
                                    key={budget.id}
                                    budget={budget}
                                    currency={currency}
                                    weeks={weeks}
                                    onEdit={() => setEditing(budget)}
                                    onRemove={() => setRemoving(budget)}
                                />
                            ))}
                        </ul>
                    ) : (
                        <Empty>
                            <EmptyHeader>
                                <EmptyTitle>
                                    No limits for {monthLabel} in {currency}
                                </EmptyTitle>
                                {category_options.length === 0 && (
                                    <EmptyDescription>
                                        <Link href={categoriesIndex()}>
                                            Create a Category
                                        </Link>{' '}
                                        to add a limit.
                                    </EmptyDescription>
                                )}
                            </EmptyHeader>
                        </Empty>
                    )}
                </Card>

                {editing !== null && (
                    <BudgetEditor
                        budget={editing === 'new' ? null : editing}
                        month={month}
                        monthLabel={monthLabel}
                        currency={currency}
                        options={category_options}
                        onClose={() => setEditing(null)}
                    />
                )}
                {removing !== null && (
                    <RemoveBudgetDialog
                        budget={removing}
                        monthLabel={monthLabel}
                        currency={currency}
                        onClose={() => setRemoving(null)}
                    />
                )}
            </main>
        </>
    );
}

Budgets.layout = {
    breadcrumbs: [{ title: 'Budgets', href: budgetsIndex() }],
    viewportConstrained: true,
};
