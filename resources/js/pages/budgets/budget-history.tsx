import { Bar, BarChart, ReferenceLine, XAxis, YAxis } from 'recharts';
import { ChartContainer } from '@/components/ui/chart';
import {
    formatCompactMonthYear,
    formatFullDate,
    formatReportingPeriod,
} from '@/lib/date-presentation';
import { formatMinorUnits } from '@/lib/format-minor-units';
import type { Currency, ReportingPeriod } from '@/types';
import { currencyColors } from './currency-colors';
import type { CategoryReport } from './index';

function historyLabel(period: ReportingPeriod) {
    if (period.unit === 'month') {
        return formatCompactMonthYear(period.date_from);
    }

    if (period.unit === 'week' || period.unit === 'custom') {
        return formatFullDate(period.date_from);
    }

    return formatReportingPeriod(period);
}

export function BudgetHistory({
    amounts,
    outside,
    currency,
    period,
}: {
    amounts: Pick<CategoryReport, 'history'>;
    outside?: boolean;
    currency: Currency;
    period: ReportingPeriod;
}) {
    const unit = period.unit === 'custom' ? 'period' : period.unit;
    const data = amounts.history.map(
        ({ period, limit_minor, actual_minor }) => ({
            period,
            budget: limit_minor === null ? null : Number(limit_minor),
            actual: Number(actual_minor),
            budgetLabel:
                limit_minor === null
                    ? '—'
                    : formatMinorUnits(limit_minor, currency),
            actualLabel: formatMinorUnits(actual_minor, currency),
        }),
    );
    const config = {
        ...(!outside && {
            budget: { label: 'Budget', color: 'var(--muted-foreground)' },
        }),
        actual: {
            label: outside ? 'Outside' : 'Actual',
            color: currencyColors[currency],
        },
    };

    if (data.length === 0) {
        return (
            <p className="py-6 text-center type-subtitle">
                No previous periods.
            </p>
        );
    }

    return (
        <section
            className="flex min-w-0 flex-1 flex-col gap-3"
            data-test="budget-history"
        >
            <h3 className="type-section-title">
                Previous {data.length} {unit}
                {data.length === 1 ? '' : 's'}
            </h3>
            <div className="grid flex-1 grid-cols-[max-content_minmax(2rem,1fr)_minmax(0,max-content)_minmax(0,max-content)] grid-rows-[auto_1fr] gap-x-2 type-meta tabular-nums">
                <div className="col-span-full grid grid-cols-subgrid items-center border-b pb-2">
                    <span className="col-span-2">
                        {period.unit === 'week' || period.unit === 'custom'
                            ? 'From'
                            : 'Period'}
                    </span>
                    {Object.entries(config).map(([key, series]) => (
                        <span
                            key={key}
                            className={
                                outside
                                    ? 'col-start-4 text-right'
                                    : 'flex items-center justify-end gap-1.5'
                            }
                        >
                            <span
                                className="size-2.5 rounded-[2px]"
                                style={{ backgroundColor: series.color }}
                            />
                            {series.label}
                        </span>
                    ))}
                </div>
                <ChartContainer
                    config={config}
                    className="col-start-2 row-start-2 aspect-auto h-full min-h-0 w-full min-w-0"
                    data-test="budget-history-chart"
                    aria-hidden="true"
                >
                    <BarChart
                        accessibilityLayer={false}
                        data={data}
                        layout="vertical"
                        barGap={2}
                        barCategoryGap="20%"
                        margin={{ top: 0, right: 0, bottom: 0, left: 0 }}
                    >
                        <XAxis type="number" hide />
                        <YAxis
                            type="category"
                            dataKey="period.date_from"
                            hide
                        />
                        <ReferenceLine
                            x={0}
                            ifOverflow="extendDomain"
                            stroke="var(--border)"
                        />
                        {Object.keys(config).map((key) => (
                            <Bar
                                key={key}
                                dataKey={key}
                                fill={`var(--color-${key})`}
                                radius={2}
                                maxBarSize={9}
                                isAnimationActive={false}
                            />
                        ))}
                    </BarChart>
                </ChartContainer>
                <dl className="col-span-full col-start-1 row-start-2 grid auto-rows-[minmax(min-content,1fr)] grid-cols-subgrid">
                    {data.map(({ period, budgetLabel, actualLabel }) => (
                        <div
                            key={period.date_from}
                            className="col-span-full grid min-h-7 grid-cols-subgrid items-center"
                        >
                            <dt title={formatReportingPeriod(period)}>
                                <span aria-hidden="true">
                                    {historyLabel(period)}
                                </span>
                                <span className="sr-only">
                                    {formatReportingPeriod(period)}
                                </span>
                            </dt>
                            {!outside && (
                                <dd className="col-start-3 text-right wrap-anywhere">
                                    <span className="sr-only">Budget </span>
                                    {budgetLabel}
                                </dd>
                            )}
                            <dd
                                className={
                                    outside
                                        ? 'col-start-4 text-right font-medium'
                                        : 'text-right font-medium wrap-anywhere text-foreground'
                                }
                            >
                                <span className="sr-only">Actual </span>
                                {actualLabel}
                            </dd>
                        </div>
                    ))}
                </dl>
            </div>
        </section>
    );
}
