import { Head, Link } from '@inertiajs/react';
import { addMonths, format, parseISO } from 'date-fns';
import {
    ChevronLeft,
    ChevronRight,
    MoreHorizontal,
    Plus,
    Wallet,
} from 'lucide-react';
import { useRef, useState } from 'react';
import type { CategoryPickerOption } from '@/components/category-picker';
import { CurrencyFilter } from '@/components/currency-filter';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Empty,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatMinorUnits } from '@/lib/format-minor-units';
import { cn } from '@/lib/utils';
import { index as budgetsIndex } from '@/routes/budgets';
import { index as categoriesIndex } from '@/routes/categories';
import type { Currency } from '@/types';
import { BudgetDetails } from './budget-details';
import { BudgetEditor, RemoveBudgetDialog } from './budget-editor';

export type Budget = {
    id: number;
    category: { path: string; archived: boolean };
    limit_minor: string;
    actual_minor: string;
    remaining_minor: string;
    weekly_actuals_minor: string[];
};

export type Week = { date_from: string; date_to: string };

type BudgetsProps = {
    month: string;
    current_month: string;
    currency: Currency;
    weeks: Week[];
    budgets: Budget[];
    category_options: CategoryPickerOption[];
};

function BudgetRow({
    budget,
    currency,
    selected,
    onSelect,
    onEdit,
    onRemove,
}: {
    budget: Budget;
    currency: Currency;
    selected: boolean;
    onSelect: () => void;
    onEdit: () => void;
    onRemove: () => void;
}) {
    const spent = formatMinorUnits(budget.actual_minor, currency);
    const limit = formatMinorUnits(budget.limit_minor, currency);

    return (
        <TableRow
            data-test="budget-row"
            data-state={selected ? 'selected' : undefined}
        >
            <TableCell className="whitespace-normal">
                <button
                    type="button"
                    className="block w-full text-left font-medium wrap-anywhere underline-offset-4 hover:underline"
                    aria-pressed={selected}
                    aria-label={`Show weekly spending for ${budget.category.path}`}
                    onClick={onSelect}
                >
                    {budget.category.path}
                </button>
                {budget.category.archived && (
                    <Badge variant="outline">Archived</Badge>
                )}
                <div className="type-meta wrap-anywhere tabular-nums sm:hidden">
                    {spent} of {limit}
                </div>
            </TableCell>
            <TableCell className="hidden text-right wrap-anywhere whitespace-normal tabular-nums sm:table-cell">
                {limit}
            </TableCell>
            <TableCell className="hidden text-right wrap-anywhere whitespace-normal tabular-nums sm:table-cell">
                {spent}
            </TableCell>
            <TableCell
                className={cn(
                    'text-right font-medium wrap-anywhere whitespace-normal tabular-nums',
                    BigInt(budget.remaining_minor) < 0n && 'text-destructive',
                )}
            >
                {formatMinorUnits(budget.remaining_minor, currency)}
            </TableCell>
            <TableCell className="text-right">
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button
                            variant="ghost"
                            size="icon"
                            aria-label={`Actions for ${budget.category.path}`}
                        >
                            <MoreHorizontal />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        <DropdownMenuGroup>
                            <DropdownMenuItem onSelect={onEdit}>
                                Edit limit
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                variant="destructive"
                                onSelect={onRemove}
                            >
                                Remove limit
                            </DropdownMenuItem>
                        </DropdownMenuGroup>
                    </DropdownMenuContent>
                </DropdownMenu>
            </TableCell>
        </TableRow>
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
    const [selectedId, setSelectedId] = useState<number | null>(null);
    const selected = budgets.find(({ id }) => id === selectedId) ?? budgets[0];
    const details = useRef<HTMLElement>(null);
    const selectedMonth = parseISO(`${month}-01`);
    const monthLabel = format(selectedMonth, 'MMMM yyyy');
    const monthHref = (month: string) =>
        budgetsIndex.url({ query: { month, currency } });

    const adjacentMonthHref = (offset: -1 | 1) =>
        monthHref(format(addMonths(selectedMonth, offset), 'yyyy-MM'));

    return (
        <>
            <Head title="Budgets" />
            <main className="flex min-h-0 flex-1 flex-col gap-5 p-4 md:p-6 xl:overflow-hidden">
                <header className="flex shrink-0 items-center justify-between gap-4">
                    <h1 className="type-page-title">Budgets</h1>
                    <Button
                        disabled={category_options.length === 0}
                        onClick={() => setEditing('new')}
                    >
                        <Plus data-icon="inline-start" /> Add limit
                    </Button>
                </header>
                <div
                    className={cn(
                        'grid min-h-0 min-w-0 flex-1 gap-4 xl:grid-rows-[minmax(0,1fr)]',
                        selected && 'xl:grid-cols-[minmax(0,1fr)_22rem]',
                    )}
                >
                    <Card className="min-h-0 min-w-0 gap-3 overflow-hidden">
                        <CardHeader className="shrink-0 gap-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <CardTitle>Monthly limits</CardTitle>
                                <CurrencyFilter
                                    value={currency}
                                    options={[
                                        { value: 'PEN', label: 'PEN' },
                                        { value: 'USD', label: 'USD' },
                                    ]}
                                    href={(nextCurrency) =>
                                        budgetsIndex.url({
                                            query: {
                                                month,
                                                currency: nextCurrency,
                                            },
                                        })
                                    }
                                />
                            </div>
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
                                                href={adjacentMonthHref(-1)}
                                                aria-label="Previous month"
                                            >
                                                <ChevronLeft />
                                            </Link>
                                        </Button>
                                    )}
                                    <span className="min-w-28 text-center type-body font-semibold tabular-nums">
                                        {monthLabel}
                                    </span>
                                    {month < '9999-12' && (
                                        <Button
                                            asChild
                                            variant="ghost"
                                            size="icon"
                                            className="size-8"
                                        >
                                            <Link
                                                href={adjacentMonthHref(1)}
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
                        </CardHeader>
                        <CardContent className="flex min-h-0 flex-1 flex-col">
                            {selected ? (
                                <div
                                    className="min-h-0 flex-1 overflow-auto [&>[data-slot=table-container]]:overflow-visible"
                                    data-test="budget-scroll"
                                >
                                    <Table
                                        className="table-fixed"
                                        aria-label="Category budgets"
                                    >
                                        <TableHeader className="sticky top-0 bg-card">
                                            <TableRow>
                                                <TableHead>Category</TableHead>
                                                <TableHead className="hidden w-24 text-right sm:table-cell">
                                                    Limit
                                                </TableHead>
                                                <TableHead className="hidden w-24 text-right sm:table-cell">
                                                    Net spent
                                                </TableHead>
                                                <TableHead className="w-24 text-right sm:w-28">
                                                    Remaining
                                                </TableHead>
                                                <TableHead className="w-12">
                                                    <span className="sr-only">
                                                        Actions
                                                    </span>
                                                </TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {budgets.map((budget) => (
                                                <BudgetRow
                                                    key={budget.id}
                                                    budget={budget}
                                                    currency={currency}
                                                    selected={
                                                        budget.id ===
                                                        selected.id
                                                    }
                                                    onSelect={() => {
                                                        setSelectedId(
                                                            budget.id,
                                                        );
                                                        details.current?.scrollIntoView(
                                                            {
                                                                block: 'nearest',
                                                            },
                                                        );
                                                    }}
                                                    onEdit={() =>
                                                        setEditing(budget)
                                                    }
                                                    onRemove={() =>
                                                        setRemoving(budget)
                                                    }
                                                />
                                            ))}
                                        </TableBody>
                                    </Table>
                                </div>
                            ) : (
                                <Empty>
                                    <EmptyHeader>
                                        <EmptyMedia variant="icon">
                                            <Wallet />
                                        </EmptyMedia>
                                        <EmptyTitle>
                                            No limits for {monthLabel} in{' '}
                                            {currency}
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
                        </CardContent>
                    </Card>
                    {selected && (
                        <aside
                            ref={details}
                            className="min-h-0 min-w-0 xl:overflow-y-auto"
                            aria-live="polite"
                        >
                            <BudgetDetails
                                budget={selected}
                                currency={currency}
                                weeks={weeks}
                            />
                        </aside>
                    )}
                </div>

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
