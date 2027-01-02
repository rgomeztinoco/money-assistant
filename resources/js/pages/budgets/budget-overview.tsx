import { differenceInCalendarDays, parseISO } from 'date-fns';
import type { ReactNode } from 'react';
import {
    CartesianGrid,
    Line,
    LineChart,
    ReferenceLine,
    XAxis,
    YAxis,
} from 'recharts';
import {
    ChartContainer,
    ChartLegend,
    ChartLegendContent,
    ChartTooltip,
    ChartTooltipContent,
} from '@/components/ui/chart';
import {
    formatContextualDate,
    formatFullDate,
    formatReportingPeriod,
} from '@/lib/date-presentation';
import { formatMinorUnits } from '@/lib/format-minor-units';
import { cn } from '@/lib/utils';
import type { Currency, ReportingPeriod } from '@/types';
import { BudgetProgress } from './budget-details';
import { currencyColors } from './currency-colors';
import type { BudgetAmounts } from './index';

const axisNumber = new Intl.NumberFormat('en', {
    notation: 'compact',
    maximumFractionDigits: 2,
});

function roundedRatio(value: bigint, divisor: bigint) {
    const half = divisor / 2n;

    return ((value < 0n ? value - half : value + half) / divisor).toString();
}

function allowanceUnit(unit: ReportingPeriod['unit'], days: number) {
    if (unit === 'week' || (unit === 'custom' && days <= 7)) {
        return { label: 'day', days: 1, units: 1 };
    }

    if (unit === 'month' || (unit === 'custom' && days <= 31)) {
        return { label: 'week', days: 7, units: 1 };
    }

    return {
        label: 'month',
        days: unit === 'custom' ? 30 : days,
        units: unit === 'year' ? 12 : unit === 'quarter' ? 3 : 1,
    };
}

function Metric({ label, value }: { label: string; value: string }) {
    return (
        <div className="min-w-0 even:text-right">
            <dt className="type-meta">{label}</dt>
            <dd className="type-row font-semibold wrap-anywhere tabular-nums">
                {value}
            </dd>
        </div>
    );
}

export function BudgetOverview({
    amounts,
    currency,
    period,
    today,
    title,
    summary,
}: {
    amounts: BudgetAmounts;
    currency: Currency;
    period: ReportingPeriod;
    today: string;
    title: string;
    summary?: ReactNode;
}) {
    const days = amounts.daily.length;
    const closed = period.date_to < today;
    const end = parseISO(period.date_to);
    const daysLeft = Math.max(
        0,
        Math.min(
            differenceInCalendarDays(end, parseISO(today)),
            differenceInCalendarDays(end, parseISO(period.date_from)) + 1,
        ),
    );
    const unit = allowanceUnit(period.unit, days);
    const spent = BigInt(amounts.actual_minor);
    const limit =
        amounts.limit_minor === null ? null : BigInt(amounts.limit_minor);
    const remaining = BigInt(amounts.available_minor ?? 0);
    const over = remaining < 0n;
    function allowance(balance: bigint, duration: number) {
        if (duration === 0) {
            return '—';
        }

        const amount = roundedRatio(
            balance * BigInt(unit.days),
            BigInt(duration * unit.units),
        );

        return formatMinorUnits(amount, currency);
    }

    return (
        <div
            className="flex min-w-0 flex-1 flex-col gap-3"
            data-test="budget-overview"
        >
            <section aria-label="Budget progress" className="grid gap-3">
                {limit !== null && (
                    <>
                        <p
                            className={cn(
                                'text-2xl font-semibold tracking-tight wrap-anywhere tabular-nums',
                                over && 'text-destructive',
                            )}
                        >
                            {`${formatMinorUnits(String(over ? -remaining : remaining), currency)} ${over ? 'over limit' : closed ? 'under budget' : 'left'}`}
                        </p>
                        {BigInt(amounts.planned_minor) > 0n && (
                            <p className="type-meta text-muted-foreground">
                                After{' '}
                                {formatMinorUnits(
                                    amounts.planned_minor,
                                    currency,
                                )}{' '}
                                reserved for bills
                                {BigInt(amounts.overdue_minor) > 0n && (
                                    <>
                                        {' '}
                                        ·{' '}
                                        {formatMinorUnits(
                                            amounts.overdue_minor,
                                            currency,
                                        )}{' '}
                                        overdue ·{' '}
                                        {formatMinorUnits(
                                            String(
                                                BigInt(amounts.planned_minor) -
                                                    BigInt(
                                                        amounts.overdue_minor,
                                                    ),
                                            ),
                                            currency,
                                        )}{' '}
                                        upcoming
                                    </>
                                )}
                            </p>
                        )}
                        {amounts.unpaid_minor !== '0' && (
                            <p className="type-meta">
                                {formatMinorUnits(
                                    amounts.unpaid_minor,
                                    currency,
                                )}{' '}
                                unpaid at close
                            </p>
                        )}
                        <div className="grid gap-1.5">
                            {limit > 0n && (
                                <BudgetProgress
                                    amounts={amounts}
                                    currency={currency}
                                    label={title}
                                />
                            )}
                            <div className="flex flex-wrap justify-between gap-x-2 type-meta tabular-nums">
                                <span>
                                    {limit === 0n
                                        ? 'Zero limit'
                                        : `${roundedRatio(spent * 100n, limit)}% used`}
                                </span>
                                <span>
                                    {closed
                                        ? 'Period closed'
                                        : daysLeft +
                                          (daysLeft === 1
                                              ? ' day left'
                                              : ' days left')}
                                </span>
                            </div>
                        </div>
                        <dl className="grid grid-cols-2 gap-x-3 gap-y-2">
                            <Metric
                                label="Budgeted spending"
                                value={formatMinorUnits(
                                    amounts.actual_minor,
                                    currency,
                                )}
                            />
                            <Metric
                                label="Budget limit"
                                value={formatMinorUnits(
                                    String(limit),
                                    currency,
                                )}
                            />
                            <Metric
                                label={`Original / ${unit.label}`}
                                value={allowance(limit, days)}
                            />
                            <Metric
                                label={`${closed ? 'Average' : 'Remaining'} / ${unit.label}`}
                                value={
                                    closed
                                        ? allowance(spent, days)
                                        : allowance(
                                              over ? 0n : remaining,
                                              daysLeft,
                                          )
                                }
                            />
                        </dl>
                    </>
                )}
                {summary}
            </section>
            {limit !== null && (
                <BudgetChart
                    amounts={amounts}
                    currency={currency}
                    period={period}
                    today={today}
                />
            )}
        </div>
    );
}

export type ChartAmounts = Pick<
    BudgetAmounts,
    'daily' | 'limit_minor' | 'actual_minor' | 'recurring_paid_minor'
>;
export function BudgetChart({
    amounts,
    currency,
    period,
    today,
}: {
    amounts: ChartAmounts;
    currency: Currency;
    period: ReportingPeriod;
    today: string;
}) {
    const days = amounts.daily.length;
    const elapsed = amounts.daily.filter((day) => day.date <= today).length;
    const spent = BigInt(amounts.actual_minor);
    const limit = amounts.limit_minor;
    const daysLeft = differenceInCalendarDays(
        parseISO(period.date_to),
        parseISO(today),
    );
    const paid = BigInt(amounts.recurring_paid_minor);
    const forecast = elapsed > 0 && daysLeft > 0;
    const data = amounts.daily.map((day, index) => ({
        date: day.date,
        actual: day.actual_minor,
        pace: day.pace_minor,
        forecast:
            forecast && day.date >= today
                ? String(
                      BigInt(
                          roundedRatio(
                              (spent - paid) * BigInt(index + 1),
                              BigInt(elapsed),
                          ),
                      ) +
                          paid +
                          (day.date === today ? 0n : BigInt(day.planned_minor)),
                  )
                : null,
    }));
    const forecastEnd = data.at(-1)?.forecast;
    const config = {
        actual: {
            label: 'Actual',
            color: currencyColors[currency],
        },
        forecast: { label: 'Forecast', color: 'var(--chart-3)' },
        pace: { label: 'Ideal pace', color: 'var(--muted-foreground)' },
    };

    return (
        <section
            className="flex min-w-0 flex-1 flex-col gap-2 border-t pt-3"
            aria-label="Cumulative spending"
        >
            <div className="flex flex-wrap items-baseline justify-between gap-x-2">
                <h3 className="type-section-title">Cumulative spending</h3>
                {forecastEnd != null && (
                    <p className="flex items-baseline gap-1 type-meta wrap-anywhere tabular-nums">
                        Forecast{' '}
                        <span className="font-semibold text-foreground">
                            {formatMinorUnits(forecastEnd, currency)}
                        </span>
                    </p>
                )}
            </div>
            {days === 0 || (elapsed === 0 && limit === null) ? (
                <p className="py-6 text-center type-subtitle">
                    No spending to show.
                </p>
            ) : (
                <ChartContainer
                    config={config}
                    className="aspect-auto h-56 w-full min-w-0 xl:h-auto xl:min-h-44 xl:flex-1"
                    role="img"
                    aria-label={`Cumulative spending in ${currency} for ${formatReportingPeriod(period)}`}
                    data-test="budget-spending-chart"
                >
                    <LineChart
                        accessibilityLayer
                        data={data}
                        margin={{ top: 18, left: 0, right: 6, bottom: 0 }}
                    >
                        <CartesianGrid vertical={false} />
                        <XAxis
                            dataKey="date"
                            tickLine={false}
                            axisLine={false}
                            height={24}
                            tickFormatter={formatContextualDate}
                            interval="preserveStartEnd"
                            minTickGap={14}
                        />
                        <YAxis
                            width={44}
                            tickCount={4}
                            tickLine={false}
                            axisLine={false}
                            allowDecimals={false}
                            tickFormatter={(value: number) =>
                                axisNumber.format(value / 100)
                            }
                        />
                        <ReferenceLine
                            y={0}
                            ifOverflow="extendDomain"
                            stroke="var(--border)"
                        />
                        {limit !== null && (
                            <ReferenceLine
                                y={Number(limit)}
                                ifOverflow="extendDomain"
                                stroke="var(--foreground)"
                                strokeOpacity={0.65}
                                label={{
                                    value: 'Limit',
                                    position: 'insideBottomLeft',
                                    offset: 4,
                                    fill: 'var(--foreground)',
                                }}
                            />
                        )}
                        <ChartTooltip
                            content={({ active, label, payload }) => (
                                <ChartTooltipContent
                                    active={active}
                                    label={label}
                                    payload={payload.filter(
                                        (item) =>
                                            label !== today ||
                                            item.dataKey !== 'forecast',
                                    )}
                                    config={config}
                                    formatLabel={(date) =>
                                        formatFullDate(String(date))
                                    }
                                    formatValue={(value) =>
                                        formatMinorUnits(
                                            String(value),
                                            currency,
                                        )
                                    }
                                />
                            )}
                        />
                        <ChartLegend
                            content={
                                <ChartLegendContent
                                    config={config}
                                    className="flex-wrap gap-3"
                                />
                            }
                        />
                        {limit !== null && (
                            <Line
                                dataKey="pace"
                                stroke="var(--color-pace)"
                                strokeWidth={1.5}
                                dot={days === 1}
                                isAnimationActive={false}
                            />
                        )}
                        {forecast && (
                            <Line
                                dataKey="forecast"
                                stroke="var(--color-forecast)"
                                strokeWidth={2}
                                strokeDasharray="5 4"
                                dot={false}
                                isAnimationActive={false}
                            />
                        )}
                        {elapsed > 0 && (
                            <Line
                                dataKey="actual"
                                stroke="var(--color-actual)"
                                strokeWidth={2.5}
                                dot={elapsed === 1}
                                isAnimationActive={false}
                            />
                        )}
                    </LineChart>
                </ChartContainer>
            )}
        </section>
    );
}
