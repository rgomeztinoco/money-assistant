import { Progress } from '@base-ui/react/progress';
import { Link } from '@inertiajs/react';
import { ArrowRight, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { formatReportingPeriod } from '@/lib/date-presentation';
import { formatMinorUnits } from '@/lib/format-minor-units';
import { reportingQuery, reportingSelection } from '@/lib/reporting-query';
import { index as breakdownIndex } from '@/routes/breakdown';
import type { Currency, ReportingPeriod } from '@/types';
import { BudgetHistory } from './budget-history';
import { BudgetOverview } from './budget-overview';
import { BudgetPlanning } from './budget-planning';
import type { Classification, GroupOption } from './budget-planning';
import { currencyColors } from './currency-colors';
import type { Budget, BudgetAmounts, CategoryReport } from './index';

export function BudgetProgress({
    amounts,
    currency,
    label,
}: {
    amounts: BudgetAmounts;
    currency: Currency;
    label: string;
}) {
    if (amounts.limit_minor === null) {
        return null;
    }

    const spent = BigInt(amounts.actual_minor);
    const limit = BigInt(amounts.limit_minor);

    return (
        <Progress.Root
            value={
                limit === 0n
                    ? spent > 0n
                        ? 100
                        : 0
                    : Math.max(
                          0,
                          Math.min(100, Number((spent * 1000n) / limit) / 10),
                      )
            }
            aria-label={`Limit used for ${label}`}
            aria-valuetext={`${formatMinorUnits(amounts.actual_minor, currency)} of ${formatMinorUnits(amounts.limit_minor, currency)}`}
        >
            <Progress.Track className="h-1.5 overflow-hidden rounded-full bg-muted">
                <Progress.Indicator
                    className="rounded-full"
                    style={{
                        backgroundColor:
                            spent > limit
                                ? 'var(--destructive)'
                                : currencyColors[currency],
                    }}
                />
            </Progress.Track>
        </Progress.Root>
    );
}

export function BudgetDetails({
    selected,
    summary,
    currency,
    period,
    today,
    onClear,
    budgets,
    classifications,
    groupOptions,
}: {
    selected: CategoryReport | undefined;
    groupOptions: GroupOption[];
    summary: BudgetAmounts;
    currency: Currency;
    period: ReportingPeriod;
    today: string;
    onClear: () => void;
    budgets: Budget[];
    classifications: Classification[];
}) {
    const amounts = selected ?? summary;
    const title =
        selected?.category.path ??
        (summary.limit_minor === null
            ? 'Spending in active categories'
            : 'All budgets');

    return (
        <Card
            className="min-h-0 min-w-0 gap-0 overflow-hidden py-0 xl:h-full"
            data-test="budget-details"
        >
            <Tabs
                defaultValue="overview"
                className="min-h-0 min-w-0 flex-1 flex-col gap-0"
            >
                <div className="shrink-0 border-b p-4">
                    <TabsList className="w-full" aria-label="Budget details">
                        <TabsTrigger value="overview">Overview</TabsTrigger>
                        {selected && (
                            <TabsTrigger value="history">History</TabsTrigger>
                        )}
                        <TabsTrigger value="planning">Planning</TabsTrigger>
                    </TabsList>
                </div>
                <div className="flex items-start justify-between gap-2 px-4 pt-4 sm:px-5">
                    <div className="min-w-0">
                        <h2 className="type-section-title wrap-anywhere">
                            {title}
                        </h2>
                        <p className="type-subtitle">
                            {formatReportingPeriod(period)}
                        </p>
                    </div>
                    {selected && (
                        <Button
                            size="icon"
                            variant="ghost"
                            aria-label="Show all budgets"
                            onClick={onClear}
                        >
                            <X />
                        </Button>
                    )}
                </div>
                <TabsContent
                    value="overview"
                    className="hidden:hidden flex min-h-0 min-w-0 flex-col gap-3 overflow-y-auto p-4 sm:px-5"
                >
                    <BudgetOverview
                        amounts={amounts}
                        title={title}
                        period={period}
                        today={today}
                        currency={currency}
                    />
                    {selected && (
                        <Button asChild variant="outline" className="shrink-0">
                            <Link
                                href={breakdownIndex({
                                    query: {
                                        ...reportingQuery(
                                            currency,
                                            reportingSelection(period),
                                        ),
                                        category: selected.category.id,
                                    },
                                })}
                            >
                                View in Breakdown <ArrowRight />
                            </Link>
                        </Button>
                    )}
                </TabsContent>
                {selected && (
                    <TabsContent
                        value="history"
                        className="hidden:hidden flex min-h-0 min-w-0 flex-col overflow-auto p-4 sm:px-5"
                    >
                        <BudgetHistory
                            amounts={selected}
                            period={period}
                            currency={currency}
                        />
                    </TabsContent>
                )}
                <TabsContent
                    value="planning"
                    className="hidden:hidden flex min-h-0 min-w-0 flex-col overflow-hidden p-4 sm:px-5"
                >
                    <BudgetPlanning
                        amounts={amounts}
                        budgets={budgets}
                        selectedId={selected?.category.id}
                        options={groupOptions}
                        classifications={classifications}
                        currency={currency}
                    />
                </TabsContent>
            </Tabs>
        </Card>
    );
}
