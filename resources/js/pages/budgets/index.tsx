import { Head, Link } from '@inertiajs/react';
import { format, parseISO } from 'date-fns';
import { ListFilter, Plus, Wallet } from 'lucide-react';
import { useRef, useState } from 'react';
import type { CategoryPickerOption } from '@/components/category-picker';
import { CurrencyFilter } from '@/components/currency-filter';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import {
    Empty,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import { cn } from '@/lib/utils';
import { index as budgetsIndex } from '@/routes/budgets';
import { index as categoriesIndex } from '@/routes/categories';
import type { Currency, ReportingPeriod } from '@/types';
import { BudgetDetails } from './budget-details';
import { BudgetEditor, RemoveBudgetDialog } from './budget-editor';
import { BudgetTable } from './budget-table';
import type { StartingCategory } from './budget-table';
import { MonthControls } from './month-controls';

export type BudgetAmounts = {
    limit_minor: string;
    actual_minor: string;
    remaining_minor: string;
    weekly_actuals_minor: string[];
};

export type BudgetSummary =
    | BudgetAmounts
    | {
          limit_minor: null;
          remaining_minor: null;
          actual_minor: string;
          weekly_actuals_minor: string[];
      };

export type Budget = BudgetAmounts & {
    id: number;
    category: {
        id: number;
        name: string;
        parent_budget_id: number | null;
        path: string;
        archived: boolean;
    };
};

export type Week = { date_from: string; date_to: string };

type BudgetsProps = {
    month: string;
    current_month: string;
    currency: Currency;
    weeks: Week[];
    period: ReportingPeriod;
    today: string;
    summary: BudgetSummary;
    starting_categories: StartingCategory[];
    budgets: Budget[];
    category_options: CategoryPickerOption[];
};

export default function Budgets({
    month,
    currency,
    weeks,
    period,
    today,
    summary,
    budgets,
    category_options,
    starting_categories,
}: BudgetsProps) {
    const [editing, setEditing] = useState<{
        budget: Budget | null;
        categoryId?: number;
    } | null>(null);
    const [removing, setRemoving] = useState<Budget | null>(null);
    const [selectedId, setSelectedId] = useState<number | null>(null);
    const [overOnly, setOverOnly] = useState(false);
    const details = useRef<HTMLDivElement>(null);
    const monthLabel = format(parseISO(period.anchor), 'MMMM yyyy');
    const over = budgets.filter(
        (budget) => BigInt(budget.remaining_minor) < 0n,
    );
    const filtered = overOnly && over.length > 0;
    const visible = filtered ? over : budgets;
    const showDetails = budgets.length > 0 || starting_categories.length > 0;
    const selected = visible.find((budget) => budget.id === selectedId);

    function selectBudget(id: number) {
        setSelectedId(id === selectedId ? null : id);
        details.current?.scrollIntoView({ block: 'nearest' });
    }

    return (
        <>
            <Head title="Budgets" />
            <main className="flex min-h-0 flex-1 flex-col gap-4 p-4 md:p-6 xl:overflow-hidden">
                <div
                    className="flex shrink-0 flex-wrap items-center justify-between gap-2"
                    data-test="budgets-context-bar"
                >
                    <CurrencyFilter
                        value={currency}
                        options={[
                            {
                                value: 'PEN',
                                label: 'PEN',
                                testId: 'reporting-currency-pen',
                            },
                            {
                                value: 'USD',
                                label: 'USD',
                                testId: 'reporting-currency-usd',
                            },
                        ]}
                        href={(nextCurrency) =>
                            budgetsIndex.url({
                                query: { month, currency: nextCurrency },
                            })
                        }
                    />
                    {over.length > 0 && (
                        <Button
                            size="sm"
                            variant={filtered ? 'secondary' : 'outline'}
                            aria-pressed={filtered}
                            onClick={() => {
                                setSelectedId(null);
                                setOverOnly(!filtered);
                            }}
                        >
                            <ListFilter /> Over limit{' '}
                            <Badge variant="secondary">{over.length}</Badge>
                        </Button>
                    )}
                </div>
                <div
                    className={cn(
                        'grid min-h-0 min-w-0 flex-1 gap-4 xl:grid-rows-[minmax(0,1fr)] xl:items-stretch xl:overflow-hidden',
                        showDetails &&
                            'xl:grid-cols-[minmax(20rem,1fr)_minmax(36rem,2fr)]',
                    )}
                >
                    {showDetails && (
                        <div
                            ref={details}
                            className="min-h-0 min-w-0 xl:h-full"
                            aria-live="polite"
                        >
                            <BudgetDetails
                                selected={selected}
                                summary={summary}
                                currency={currency}
                                period={period}
                                today={today}
                                weeks={weeks}
                                onClear={() => setSelectedId(null)}
                                hasNestedLimits={budgets.some(
                                    (budget) =>
                                        budget.category.parent_budget_id !==
                                        null,
                                )}
                            />
                        </div>
                    )}
                    <Card className="min-h-0 min-w-0 gap-0 overflow-hidden py-0 xl:h-full">
                        <div
                            className="flex shrink-0 flex-wrap items-center justify-between gap-2 border-b p-4"
                            data-test="budget-limits-header"
                        >
                            <div className="flex items-center gap-2">
                                <h2 className="type-section-title">
                                    Category limits
                                </h2>
                                {budgets.length > 0 && (
                                    <Badge variant="secondary">
                                        {visible.length}
                                    </Badge>
                                )}
                            </div>
                            <Button
                                variant="outline"
                                disabled={category_options.length === 0}
                                onClick={() => setEditing({ budget: null })}
                            >
                                <Plus /> Add limit
                            </Button>
                        </div>
                        {showDetails ? (
                            <BudgetTable
                                budgets={visible}
                                startingCategories={starting_categories}
                                currency={currency}
                                selectedId={selectedId}
                                onSelect={selectBudget}
                                onEdit={(budget) => setEditing({ budget })}
                                onRemove={setRemoving}
                                onAdd={(categoryId) =>
                                    setEditing({ budget: null, categoryId })
                                }
                            />
                        ) : (
                            <Empty>
                                <EmptyHeader>
                                    <EmptyMedia variant="icon">
                                        <Wallet />
                                    </EmptyMedia>
                                    <EmptyTitle>
                                        No limits for {monthLabel} in {currency}
                                    </EmptyTitle>
                                    <EmptyDescription>
                                        {category_options.length === 0 ? (
                                            <>
                                                <Link href={categoriesIndex()}>
                                                    Create a Category
                                                </Link>{' '}
                                                to add a limit.
                                            </>
                                        ) : (
                                            'Add a category limit to track monthly and weekly spending.'
                                        )}
                                    </EmptyDescription>
                                </EmptyHeader>
                            </Empty>
                        )}
                    </Card>
                </div>

                {editing !== null && (
                    <BudgetEditor
                        budget={editing.budget}
                        categoryId={editing.categoryId}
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

Budgets.layout = ({ month, current_month, currency }: BudgetsProps) => ({
    breadcrumbs: [
        {
            title: 'Budgets',
            href: budgetsIndex({ query: { month, currency } }),
        },
    ],
    headerActions: (
        <MonthControls
            month={month}
            currentMonth={current_month}
            currency={currency}
        />
    ),
    viewportConstrained: true,
});
