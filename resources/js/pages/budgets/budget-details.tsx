import { Progress } from '@base-ui/react/progress';
import { Link } from '@inertiajs/react';
import { format, parseISO } from 'date-fns';
import { ArrowRight, X } from 'lucide-react';
import { Bar, BarChart, ReferenceLine, XAxis, YAxis } from 'recharts';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { ChartContainer } from '@/components/ui/chart';
import { formatMinorUnits } from '@/lib/format-minor-units';
import { cn } from '@/lib/utils';
import { index as breakdownIndex } from '@/routes/breakdown';
import type { Currency, ReportingPeriod } from '@/types';
import type { Budget, BudgetAmounts, BudgetSummary, Week } from './index';

function formatWeek(week: Week): string {
    const end = format(parseISO(week.date_to), 'd MMM');

    return week.date_from === week.date_to
        ? end
        : `${format(parseISO(week.date_from), 'd')}–${end}`;
}

export function BudgetProgress({
    amounts,
    currency,
    label,
}: {
    amounts: BudgetAmounts;
    currency: Currency;
    label: string;
}) {
    const spent = BigInt(amounts.actual_minor);
    const limit = BigInt(amounts.limit_minor);

    return (
        <Progress.Root
            value={Math.max(
                0,
                Math.min(100, Number((spent * 1000n) / limit) / 10),
            )}
            aria-label={`Monthly limit used for ${label}`}
            aria-valuetext={`${formatMinorUnits(amounts.actual_minor, currency)} of ${formatMinorUnits(amounts.limit_minor, currency)}`}
        >
            <Progress.Track className="h-1.5 overflow-hidden rounded-full bg-muted">
                <Progress.Indicator
                    className={cn(
                        'rounded-full',
                        currency === 'PEN' ? 'bg-chart-1' : 'bg-chart-2',
                        spent > limit && 'bg-destructive',
                    )}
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
    weeks,
    today,
    onClear,
    hasNestedLimits,
}: {
    selected: Budget | undefined;
    summary: BudgetSummary;
    currency: Currency;
    period: ReportingPeriod;
    weeks: Week[];
    today: string;
    onClear: () => void;
    hasNestedLimits: boolean;
}) {
    const amounts = selected ?? summary;
    const remaining = BigInt(amounts.remaining_minor ?? 0);
    const overLimit = remaining < 0n;
    const title =
        selected?.category.path ??
        (amounts.limit_minor === null
            ? 'Spending in active categories'
            : 'Monthly budget');
    const monthLabel = format(parseISO(period.anchor), 'MMMM yyyy');
    const weekly = weeks.map((week, index) => ({
        label: formatWeek(week),
        amount:
            week.date_from > today
                ? '—'
                : formatMinorUnits(
                      amounts.weekly_actuals_minor[index],
                      currency,
                  ),
        spent: Number(amounts.weekly_actuals_minor[index]),
    }));

    return (
        <Card
            className="min-h-0 min-w-0 gap-0 overflow-hidden py-0 xl:h-full"
            data-test="budget-details"
        >
            <CardContent className="flex min-h-0 flex-1 flex-col gap-6 overflow-y-auto p-4 sm:p-6">
                <section aria-label="Monthly progress" className="grid gap-4">
                    <div className="flex items-start justify-between gap-2">
                        <div className="min-w-0">
                            <h2 className="type-section-title wrap-anywhere">
                                {title}
                            </h2>
                            <p className="type-subtitle">{monthLabel}</p>
                        </div>
                        {selected && (
                            <Button
                                size="icon"
                                variant="ghost"
                                aria-label="Show monthly budget"
                                onClick={onClear}
                            >
                                <X />
                            </Button>
                        )}
                    </div>
                    {amounts.limit_minor === null ? (
                        <div className="grid gap-3">
                            <p className="text-2xl font-semibold tracking-tight wrap-anywhere tabular-nums">
                                {formatMinorUnits(
                                    amounts.actual_minor,
                                    currency,
                                )}{' '}
                                spent
                            </p>
                            <p className="type-subtitle">
                                No limits for {monthLabel} in {currency}. Set a
                                monthly limit to track what’s left.
                            </p>
                        </div>
                    ) : (
                        <div className="grid gap-3">
                            <p
                                className={cn(
                                    'text-2xl font-semibold tracking-tight wrap-anywhere tabular-nums',
                                    overLimit && 'text-destructive',
                                )}
                            >
                                {formatMinorUnits(
                                    String(overLimit ? -remaining : remaining),
                                    currency,
                                )}{' '}
                                {overLimit ? 'over limit' : 'left'}
                            </p>
                            <BudgetProgress
                                amounts={amounts}
                                currency={currency}
                                label={title}
                            />
                            <dl className="grid grid-cols-2 gap-3">
                                <div className="min-w-0">
                                    <dt className="type-meta">Net spent</dt>
                                    <dd className="type-row font-semibold wrap-anywhere tabular-nums">
                                        {formatMinorUnits(
                                            amounts.actual_minor,
                                            currency,
                                        )}
                                    </dd>
                                </div>
                                <div className="min-w-0 text-right">
                                    <dt className="type-meta">Monthly limit</dt>
                                    <dd className="type-row font-semibold wrap-anywhere tabular-nums">
                                        {formatMinorUnits(
                                            amounts.limit_minor,
                                            currency,
                                        )}
                                    </dd>
                                </div>
                            </dl>
                        </div>
                    )}
                </section>
                <section
                    className="flex min-w-0 flex-1 flex-col gap-3 border-t pt-5"
                    aria-label="Weekly net spending"
                >
                    <h2 className="type-section-title">Weekly net spending</h2>
                    <div className="grid flex-1 grid-cols-[auto_minmax(0,1fr)_minmax(0,max-content)] items-center gap-x-3">
                        <ChartContainer
                            config={{
                                spent: {
                                    label: 'Net spent',
                                    color:
                                        currency === 'PEN'
                                            ? 'var(--chart-1)'
                                            : 'var(--chart-2)',
                                },
                            }}
                            className="col-start-2 row-start-1 aspect-auto h-full min-h-0 w-full min-w-0"
                            aria-hidden="true"
                        >
                            <BarChart
                                accessibilityLayer={false}
                                data={weekly}
                                layout="vertical"
                                margin={{
                                    left: 0,
                                    right: 0,
                                    top: 0,
                                    bottom: 0,
                                }}
                            >
                                <XAxis type="number" hide />
                                <YAxis type="category" dataKey="label" hide />
                                <ReferenceLine x={0} stroke="var(--border)" />
                                <Bar
                                    dataKey="spent"
                                    fill="var(--color-spent)"
                                    radius={3}
                                    maxBarSize={16}
                                    isAnimationActive={false}
                                />
                            </BarChart>
                        </ChartContainer>
                        <dl className="col-span-full col-start-1 row-start-1 grid h-full auto-rows-fr grid-cols-subgrid type-row tabular-nums">
                            {weekly.map(({ label, amount }) => (
                                <div
                                    key={label}
                                    className="col-span-full grid min-h-9 grid-cols-subgrid items-center"
                                >
                                    <dt className="type-meta">{label}</dt>
                                    <dd className="col-start-3 text-right wrap-anywhere">
                                        {amount}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </div>
                </section>
                {selected ? (
                    <Button asChild variant="outline" className="shrink-0">
                        <Link
                            href={breakdownIndex({
                                query: {
                                    currency,
                                    period: 'month',
                                    anchor: period.anchor,
                                    category: selected.category.id,
                                },
                            })}
                        >
                            View in Breakdown <ArrowRight />
                        </Link>
                    </Button>
                ) : (
                    hasNestedLimits && (
                        <p className="type-meta">
                            Parent limits include their subcategories. Each
                            amount counts once in the monthly total.
                        </p>
                    )
                )}
            </CardContent>
        </Card>
    );
}
