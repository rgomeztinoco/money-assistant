import { Head, Link } from '@inertiajs/react';
import { ChevronDown, ChevronUp, ListFilter, Plus, Wallet } from 'lucide-react';
import { useRef, useState } from 'react';
import type { CategoryPickerOption } from '@/components/category-picker';
import { CurrencyFilter } from '@/components/currency-filter';
import { PeriodControls } from '@/components/period-controls';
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
import { formatReportingPeriod } from '@/lib/date-presentation';
import { reportingQuery, reportingSelection } from '@/lib/reporting-query';
import { index as budgetsIndex } from '@/routes/budgets';
import { index as categoriesIndex } from '@/routes/categories';
import type { Currency, ReportingPeriod } from '@/types';
import { BudgetDetails } from './budget-details';
import { BudgetEditor, RemoveBudgetDialog } from './budget-editor';
import type {
    Classification,
    BudgetGroup,
    GroupOption,
} from './budget-planning';
import { BudgetTable } from './budget-table';

import type { Commitment, EditorMonths } from './commitments';

export type BudgetAmounts = {
    commitments: Commitment[];
    limit_minor: string | null;
    actual_minor: string;
    available_minor: string | null;
    planned_minor: string;
    overdue_minor: string;
    recurring_paid_minor: string;
    daily: {
        planned_minor: string;
        date: string;
        actual_minor: string | null;
        pace_minor: string;
    }[];
};

export type CategoryReport = BudgetAmounts & {
    uncovered_minor?: string | null;
    category: { id: number; path: string };
    history: {
        period: ReportingPeriod;
        limit_minor: string | null;
        actual_minor: string;
    }[];
};

export type Budget = CategoryReport & {
    id: number;
    limit_minor: string;
    available_minor: string;
    monthly: Record<
        string,
        { id: number; limit_minor: string; period_minor: string }
    >;
    category: {
        id: number;
        name: string;
        parent_budget_id: number | null;
        path: string;
        archived: boolean;
        group: BudgetGroup;
    };
};

type BudgetsProps = {
    editor_months: EditorMonths;
    classifications: Classification[];
    months: string[];
    currency: Currency;
    period: ReportingPeriod;
    today: string;
    summary: BudgetAmounts;
    unbudgeted: CategoryReport[];
    group_options: GroupOption[];
    budgets: Budget[];
    category_options: CategoryPickerOption[];
};

export default function Budgets({
    editor_months,
    months,
    currency,
    classifications,
    period,
    today,
    summary,
    budgets,
    category_options,
    unbudgeted,
    group_options,
}: BudgetsProps) {
    const [editing, setEditing] = useState<{
        budget: Budget | null;
        categoryId?: number;
    } | null>(null);
    const [removing, setRemoving] = useState<Budget | null>(null);
    const [selectedCategoryId, setSelectedCategoryId] = useState<number | null>(
        null,
    );
    const [showAll, setShowAll] = useState(false);
    const [overOnly, setOverOnly] = useState(false);
    const details = useRef<HTMLDivElement>(null);
    const periodLabel = formatReportingPeriod(period);
    const month = months.includes(today.slice(0, 7))
        ? today.slice(0, 7)
        : months[0];
    const over = budgets.filter(
        (budget) => BigInt(budget.available_minor) < 0n,
    );
    const filtered = overOnly && over.length > 0;
    const visible = filtered ? over : budgets;
    const categoriesWithActivity = unbudgeted.filter(
        (row) => row.uncovered_minor != null,
    );
    const withoutLimits = filtered
        ? []
        : showAll
          ? unbudgeted
          : categoriesWithActivity;
    const showDetails = visible.length > 0 || withoutLimits.length > 0;
    const selected = [...visible, ...withoutLimits].find(
        (row) => row.category.id === selectedCategoryId,
    );

    function selectCategory(categoryId: number) {
        setSelectedCategoryId(
            categoryId === selectedCategoryId ? null : categoryId,
        );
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
                                query: reportingQuery(
                                    nextCurrency,
                                    reportingSelection(period),
                                ),
                            })
                        }
                    />
                    {over.length > 0 && (
                        <Button
                            size="sm"
                            variant={filtered ? 'secondary' : 'outline'}
                            aria-pressed={filtered}
                            onClick={() => {
                                setSelectedCategoryId(null);
                                setOverOnly(!filtered);
                            }}
                        >
                            <ListFilter /> Over limit{' '}
                            <Badge variant="secondary">{over.length}</Badge>
                        </Button>
                    )}
                </div>
                <div className="grid min-h-0 min-w-0 flex-1 gap-4 xl:grid-cols-[minmax(33rem,1.3fr)_minmax(23rem,1fr)] xl:grid-rows-[minmax(0,1fr)] xl:items-stretch xl:overflow-hidden">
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
                                unbudgeted={withoutLimits}
                                currency={currency}
                                selectedId={selectedCategoryId}
                                onSelect={selectCategory}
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
                                        No limits for {periodLabel} in{' '}
                                        {currency}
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
                                            'Add a category limit to track spending over time.'
                                        )}
                                    </EmptyDescription>
                                </EmptyHeader>
                            </Empty>
                        )}
                        {!filtered &&
                            categoriesWithActivity.length <
                                unbudgeted.length && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    className="shrink-0 rounded-none border-t"
                                    aria-expanded={showAll}
                                    onClick={() => {
                                        if (
                                            showAll &&
                                            selected?.daily.length === 0
                                        ) {
                                            setSelectedCategoryId(null);
                                        }

                                        setShowAll(!showAll);
                                    }}
                                >
                                    {showAll ? <ChevronUp /> : <ChevronDown />}
                                    {showAll
                                        ? 'Hide categories without activity'
                                        : 'Show all categories'}
                                </Button>
                            )}
                    </Card>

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
                            budgets={budgets}
                            classifications={classifications}
                            groupOptions={group_options}
                            onClear={() => setSelectedCategoryId(null)}
                        />
                    </div>
                </div>

                {editing !== null && (
                    <BudgetEditor
                        editorMonths={editor_months}
                        budget={editing.budget}
                        categoryId={editing.categoryId}
                        month={month}
                        months={months}
                        currency={currency}
                        options={category_options}
                        onClose={() => setEditing(null)}
                    />
                )}
                {removing !== null && (
                    <RemoveBudgetDialog
                        budget={removing}
                        month={month}
                        months={months}
                        currency={currency}
                        onClose={(removed) => {
                            if (
                                removed &&
                                selectedCategoryId === removing.category.id
                            ) {
                                setSelectedCategoryId(null);
                            }

                            setRemoving(null);
                        }}
                    />
                )}
            </main>
        </>
    );
}

Budgets.layout = ({ period, today, currency }: BudgetsProps) => ({
    breadcrumbs: [
        {
            title: 'Budgets',
            href: budgetsIndex({
                query: reportingQuery(currency, reportingSelection(period)),
            }),
        },
    ],
    headerActions: (
        <PeriodControls
            period={period}
            today={today}
            href={(selection) =>
                budgetsIndex.url({ query: reportingQuery(currency, selection) })
            }
        />
    ),
    viewportConstrained: true,
});
