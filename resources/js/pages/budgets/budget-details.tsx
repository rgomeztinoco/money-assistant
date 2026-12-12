import { Progress } from '@base-ui/react/progress';
import { format, parseISO } from 'date-fns';
import { Bar, BarChart, ReferenceLine, XAxis, YAxis } from 'recharts';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { ChartContainer } from '@/components/ui/chart';
import { formatMinorUnits } from '@/lib/format-minor-units';
import { cn } from '@/lib/utils';
import type { Currency } from '@/types';
import type { Budget, Week } from './index';

function formatWeek(week: Week): string {
    const end = format(parseISO(week.date_to), 'd MMM');

    return week.date_from === week.date_to
        ? end
        : `${format(parseISO(week.date_from), 'd')}–${end}`;
}

export function BudgetDetails({
    budget,
    currency,
    weeks,
}: {
    budget: Budget;
    currency: Currency;
    weeks: Week[];
}) {
    const actual = BigInt(budget.actual_minor);
    const limit = BigInt(budget.limit_minor);
    const overLimit = actual > limit;
    const remaining = BigInt(budget.remaining_minor);
    const spent = formatMinorUnits(budget.actual_minor, currency);
    const monthlyLimit = formatMinorUnits(budget.limit_minor, currency);
    const weekly = weeks.map((week, index) => ({
        label: formatWeek(week),
        amount: formatMinorUnits(budget.weekly_actuals_minor[index], currency),
        spent: Number(budget.weekly_actuals_minor[index]),
    }));

    return (
        <Card className="min-w-0 gap-4" data-test="budget-details">
            <CardHeader>
                <CardTitle className="wrap-anywhere">
                    {budget.category.path}
                </CardTitle>
            </CardHeader>
            <CardContent className="grid gap-5">
                <section
                    aria-label="Monthly progress"
                    className="grid min-w-0 gap-2"
                >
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
                    <Progress.Root
                        value={Number((actual * 1000n) / limit) / 10}
                        aria-label={`Monthly limit used for ${budget.category.path}`}
                        aria-valuetext={`${spent} of ${monthlyLimit}`}
                    >
                        <Progress.Track className="h-1.5 overflow-hidden rounded-full bg-muted">
                            <Progress.Indicator
                                className={cn(
                                    'rounded-full bg-chart-2',
                                    overLimit && 'bg-destructive',
                                )}
                            />
                        </Progress.Track>
                    </Progress.Root>
                    <p className="type-subtitle wrap-anywhere tabular-nums">
                        {spent} of {monthlyLimit} spent
                    </p>
                </section>
                <section
                    className="grid min-w-0 gap-2 border-t pt-4"
                    aria-label="Weekly net spending"
                >
                    <h2 className="type-section-title">Weekly net spending</h2>
                    <div className="grid grid-cols-[auto_minmax(0,1fr)_minmax(0,max-content)] items-center gap-x-3">
                        <ChartContainer
                            config={{
                                spent: {
                                    label: 'Net spent',
                                    color: 'var(--chart-2)',
                                },
                            }}
                            className="col-start-2 row-start-1 aspect-auto w-full min-w-0"
                            style={{ height: weekly.length * 36 }}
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
                                    maxBarSize={14}
                                    isAnimationActive={false}
                                />
                            </BarChart>
                        </ChartContainer>
                        <dl className="col-span-full col-start-1 row-start-1 grid grid-cols-subgrid type-row tabular-nums">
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
            </CardContent>
        </Card>
    );
}
