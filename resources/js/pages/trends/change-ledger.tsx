import { Link } from '@inertiajs/react';
import {
    ArrowLeft,
    ArrowDownRight,
    ArrowRight,
    ArrowUpRight,
} from 'lucide-react';
import { useRef, useState } from 'react';
import type { ReactNode } from 'react';
import {
    Bar,
    BarChart,
    CartesianGrid,
    Cell,
    ReferenceLine,
    XAxis,
} from 'recharts';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { ChartContainer, ChartTooltip } from '@/components/ui/chart';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import {
    formatCompactMonthYear,
    formatContextualDate,
    formatDateRange,
} from '@/lib/date-presentation';
import { formatMinorUnits } from '@/lib/format-minor-units';
import {
    categoryBreakdownUrl,
    periodBreakdownUrl,
} from '@/lib/transaction-filter-url';
import { cn } from '@/lib/utils';

import type { ComparisonPeriod, Finding, Period, TrendReport } from './types';

function absoluteAmount(amount: string): string {
    return amount.startsWith('-') ? amount.slice(1) : amount;
}

function findingName(finding: Finding): string {
    return finding.kind === 'category'
        ? finding.category.name
        : finding.merchant;
}

function findingIdentity(finding: Finding): string {
    if (finding.kind === 'category') {
        return `${finding.currency}:category:${finding.category.id ?? 'uncategorized'}`;
    }

    return `${finding.currency}:merchant:${finding.merchant}`;
}

function findingTestSegment(finding: Finding): string {
    if (finding.kind === 'category') {
        return `category-${finding.category.id ?? 'uncategorized'}`;
    }

    const merchantKey = finding.merchant
        .toLowerCase()
        .replace(/[^\p{L}\p{N}]+/gu, '-')
        .replace(/^-|-$/g, '');

    return `merchant-${merchantKey}`;
}

function findingTestId(finding: Finding): string {
    return `${finding.currency.toLowerCase()}-${findingTestSegment(finding)}`;
}

function findingUrl(finding: Finding, period: Period) {
    if (finding.kind === 'category') {
        return categoryBreakdownUrl({
            currency: finding.currency,
            period,
            categoryId: finding.category.id,
        });
    }

    return periodBreakdownUrl({
        currency: finding.currency,
        period,
        merchant: finding.merchant,
    });
}

function FindingChange({ finding }: { finding: Finding }) {
    const decreased = finding.change_minor.startsWith('-');
    const Icon = decreased ? ArrowDownRight : ArrowUpRight;
    const testId = findingTestId(finding);

    return (
        <span
            className={cn(
                'inline-flex items-center justify-end gap-1 whitespace-nowrap tabular-nums',
                decreased ? 'text-chart-2' : 'text-chart-1',
            )}
            data-direction={decreased ? 'down' : 'up'}
            data-test={`trend-change-${testId}`}
        >
            <Icon className="size-3.5" />
            <span className="sr-only">{decreased ? 'Down' : 'Up'} </span>
            {formatMinorUnits(
                absoluteAmount(finding.change_minor),
                finding.currency,
            )}
        </span>
    );
}

function TrendSparkline({ finding }: { finding: Finding }) {
    const values = finding.period_totals_minor.map(Number);
    const minimum = Math.min(...values);
    const maximum = Math.max(...values);
    const spread = maximum - minimum;
    const width = 72;
    const height = 24;
    const padding = 2;
    const points = values
        .map((value, index) => {
            const x =
                padding +
                (index / Math.max(values.length - 1, 1)) *
                    (width - padding * 2);
            const y =
                spread === 0
                    ? height / 2
                    : padding +
                      ((maximum - value) / spread) * (height - padding * 2);

            return `${x},${y}`;
        })
        .join(' ');
    const decreased = finding.change_minor.startsWith('-');
    const lastPoint = points.split(' ').at(-1)?.split(',') ?? ['0', '0'];
    const colorClass = decreased ? 'text-chart-2' : 'text-chart-1';

    return (
        <svg
            viewBox={`0 0 ${width} ${height}`}
            className={cn('h-6 w-[4.5rem]', colorClass)}
            role="img"
            aria-label={`${findingName(finding)} trend over seven periods`}
            data-test={`trend-sparkline-${findingTestId(finding)}`}
        >
            <polyline
                points={points}
                fill="none"
                stroke="currentColor"
                strokeWidth="2"
                strokeLinecap="round"
                strokeLinejoin="round"
                vectorEffect="non-scaling-stroke"
            />
            <circle
                cx={lastPoint[0]}
                cy={lastPoint[1]}
                r="2.5"
                fill="currentColor"
            />
        </svg>
    );
}

export function ChangeLedger({
    reports,
    period,
    comparisons,
    today,
    children,
}: {
    reports: TrendReport[];
    period: Period;
    comparisons: ComparisonPeriod[];
    today: string;
    children: ReactNode;
}) {
    const [kind, setKind] = useState('category');
    const [selected, setSelected] = useState<string | null>(null);
    const rows = reports
        .flatMap((report) => report.findings)
        .filter((item) => item.kind === kind);
    const active = rows.find((row) => findingIdentity(row) === selected);
    const hasActivity = reports.some((r) => r.summary !== null);
    const detail = useRef<HTMLDivElement>(null);

    return (
        <>
            <Card
                className="min-h-0 min-w-0 gap-3 overflow-hidden py-4"
                data-test="trends-changes"
            >
                <div className="grid gap-3 px-4">
                    <div className="flex items-center justify-between gap-2">
                        <h2 className="type-section-title">Spending changes</h2>
                        <Badge variant="secondary">{rows.length}</Badge>
                    </div>
                    <Tabs
                        value={kind}
                        onValueChange={(v) => {
                            setKind(v);
                            setSelected(null);
                        }}
                    >
                        <TabsList
                            className="w-full"
                            aria-label="Group spending changes"
                        >
                            <TabsTrigger value="category">
                                Categories
                            </TabsTrigger>
                            <TabsTrigger value="merchant">
                                Merchants
                            </TabsTrigger>
                        </TabsList>
                    </Tabs>
                    <p className="type-meta">
                        Largest changes from the median of six prior periods, by
                        currency.
                    </p>
                </div>
                <div
                    className="min-h-0 overflow-y-auto px-2 max-xl:max-h-80"
                    data-test="trends-changes-list"
                >
                    {!rows.length && (
                        <p className="p-4 type-subtitle">
                            {hasActivity
                                ? 'No material findings for this view.'
                                : 'No activity in this period.'}
                        </p>
                    )}
                    {rows.map((row) => (
                        <button
                            type="button"
                            key={findingIdentity(row)}
                            aria-pressed={active === row}
                            data-test={'trend-select-' + findingTestId(row)}
                            className="grid w-full grid-cols-[minmax(0,1fr)_auto] items-center gap-2 rounded-lg p-3 text-left text-sm hover:bg-muted aria-pressed:bg-muted sm:grid-cols-[minmax(0,1fr)_auto_auto]"
                            onClick={() => {
                                setSelected(
                                    active === row
                                        ? null
                                        : findingIdentity(row),
                                );

                                if (
                                    !window.matchMedia('(min-width:1280px)')
                                        .matches
                                ) {
                                    requestAnimationFrame(() =>
                                        detail.current?.scrollIntoView({
                                            block: 'start',
                                        }),
                                    );
                                }
                            }}
                        >
                            <span className="grid min-w-0 gap-1">
                                <span
                                    className="truncate font-medium"
                                    title={findingName(row)}
                                >
                                    {findingName(row)}
                                </span>
                                <span className="type-meta">
                                    {formatMinorUnits(
                                        row.current_total_minor,
                                        row.currency,
                                    )}{' '}
                                    spent
                                </span>
                            </span>
                            <span className="hidden sm:block">
                                <TrendSparkline finding={row} />
                            </span>
                            <FindingChange finding={row} />
                        </button>
                    ))}
                </div>
            </Card>
            <div
                className="min-h-0 min-w-0 scroll-mt-16"
                ref={detail}
                data-test="trends-detail"
            >
                {active ? (
                    <FindingDetail
                        finding={active}
                        period={period}
                        comparisons={comparisons}
                        today={today}
                        clear={() => setSelected(null)}
                    />
                ) : (
                    children
                )}
            </div>
        </>
    );
}

function FindingDetail({
    finding,
    period,
    comparisons,
    today,
    clear,
}: {
    finding: Finding;
    period: Period;
    comparisons: ComparisonPeriod[];
    today: string;
    clear: () => void;
}) {
    const money = (value: string) => formatMinorUnits(value, finding.currency);
    const count = finding.current_transaction_count;
    const ranges = [...comparisons].reverse().concat({
        date_from: period.date_from,
        date_to: period.date_to > today ? today : period.date_to,
    });
    const data = ranges.map(({ date_from, date_to }, i) => ({
        label:
            period.unit === 'month'
                ? formatCompactMonthYear(date_from).split(' ')[0]
                : formatContextualDate(date_from),
        range: formatDateRange(date_from, date_to),
        amount: Number(finding.period_totals_minor[i]),
        display: money(finding.period_totals_minor[i]),
    }));
    const unusual = finding.unusual_transaction;

    return (
        <Card className="h-full min-h-0 min-w-0 gap-4 overflow-hidden p-4 sm:p-6">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="min-w-0 truncate text-xl font-semibold">
                    {findingName(finding)}
                </h2>
                <Button size="sm" variant="outline" onClick={clear}>
                    <ArrowLeft />
                    Total spending
                </Button>
            </div>
            <div>
                <div className="flex flex-wrap items-center gap-3">
                    <span className="text-2xl font-semibold tabular-nums">
                        {money(finding.current_total_minor)}
                    </span>
                    <FindingChange finding={finding} />
                </div>
                <p className="mt-1 type-subtitle">
                    {data.at(-1)?.range} · Median{' '}
                    {money(finding.typical_total_minor)} for the same span in
                    prior periods
                </p>
            </div>
            <div className="flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto">
                <ChartContainer
                    config={{
                        amount: {
                            label: 'Net spending',
                            color: 'var(--chart-2)',
                        },
                    }}
                    className="h-56 w-full min-w-0 xl:min-h-48 xl:flex-1"
                    role="img"
                    aria-label={data
                        .map((d) => d.range + ' ' + d.display)
                        .join(', ')}
                >
                    <BarChart
                        data={data}
                        margin={{ top: 18, left: 5, right: 5 }}
                    >
                        <CartesianGrid vertical={false} />
                        <XAxis
                            dataKey="label"
                            tickLine={false}
                            axisLine={false}
                            tickMargin={8}
                        />
                        <ReferenceLine y={0} stroke="var(--border)" />
                        <ChartTooltip
                            content={({ active, payload }) =>
                                active && payload?.length ? (
                                    <div className="rounded-lg border bg-background p-3 text-sm shadow">
                                        {payload[0].payload.range}
                                        <div className="font-semibold">
                                            {payload[0].payload.display}
                                        </div>
                                    </div>
                                ) : null
                            }
                        />
                        <Bar
                            dataKey="amount"
                            maxBarSize={58}
                            radius={4}
                            isAnimationActive={false}
                        >
                            {data.map((d, i) => (
                                <Cell
                                    key={d.range}
                                    fill={
                                        i !== data.length - 1
                                            ? 'var(--muted-foreground)'
                                            : finding.change_minor.startsWith(
                                                    '-',
                                                )
                                              ? 'var(--chart-2)'
                                              : 'var(--chart-1)'
                                    }
                                    fillOpacity={
                                        i === data.length - 1 ? 1 : 0.32
                                    }
                                />
                            ))}
                        </Bar>
                    </BarChart>
                </ChartContainer>
                <div className="grid gap-2 border-t pt-4 text-sm">
                    <p data-test={'trend-frequency-' + findingTestId(finding)}>
                        {count} {count === 1 ? 'transaction' : 'transactions'}{' '}
                        this period, compared with{' '}
                        {finding.typical_transaction_count} on average.
                        {count > 0 &&
                            ' Average amount ' +
                                money(
                                    String(
                                        BigInt(finding.current_total_minor) /
                                            BigInt(count),
                                    ),
                                ) +
                                '.'}
                    </p>
                    {unusual && (
                        <p className="break-words">
                            Unusually large transaction ·{' '}
                            <strong>{unusual.description}</strong> ·{' '}
                            {money(unusual.amount_minor)}
                        </p>
                    )}
                    <Button
                        asChild
                        size="sm"
                        variant="outline"
                        className="mt-1 w-fit"
                    >
                        <Link
                            href={findingUrl(finding, period)}
                            data-test={
                                'trend-breakdown-' + findingTestId(finding)
                            }
                        >
                            View transactions <ArrowRight />
                        </Link>
                    </Button>
                </div>
            </div>
        </Card>
    );
}
