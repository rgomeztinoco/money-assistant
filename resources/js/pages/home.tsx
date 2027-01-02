import { Head, Link } from '@inertiajs/react';
import {
    ArrowRight,
    CircleDollarSign,
    Landmark,
    PiggyBank,
} from 'lucide-react';
import { useState, useSyncExternalStore } from 'react';
import {
    CartesianGrid,
    Line,
    LineChart,
    ReferenceLine,
    XAxis,
    YAxis,
} from 'recharts';
import { CurrencyFilter } from '@/components/currency-filter';

import { PeriodControls } from '@/components/period-controls';
import { SourceCoverage } from '@/components/source-coverage';
import type { RecordedCoverageSource } from '@/components/source-coverage';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    ChartContainer,
    ChartLegend,
    ChartLegendContent,
    ChartTooltip,
    ChartTooltipContent,
} from '@/components/ui/chart';
import type { ChartConfig } from '@/components/ui/chart';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';

import {
    formatContextualDate,
    formatDateRange,
    formatCompactMonthYear,
    formatReportingPeriod,
} from '@/lib/date-presentation';
import { formatMinorUnits } from '@/lib/format-minor-units';
import { reportingQuery, reportingSelection } from '@/lib/reporting-query';
import { periodBreakdownUrl } from '@/lib/transaction-filter-url';
import { home } from '@/routes';
import { index as budgetsIndex } from '@/routes/budgets';
import { show as showDebt, index as debtsIndex } from '@/routes/debts';
import { create as createStatementImport } from '@/routes/statement_imports';
import { index as yearlyPaymentsIndex } from '@/routes/yearly_payments';
import type {
    Currency,
    ReportingPeriod,
    ReportingPeriodSelection,
} from '@/types';
import type { ChartAmounts } from './budgets/budget-overview';
import { BudgetChart } from './budgets/budget-overview';
import type { SpendingTotals } from './budgets/outside-spending';
import { SpendingSummary } from './budgets/outside-spending';

type Period = ReportingPeriod;

type Summary = {
    net_spending_minor: string;
    income_minor: string;
    moved_to_savings_minor: string;
    debt_payments_made_minor: string;
    debt_payments_received_minor: string;
};

type PulseEvidence = {
    id: number;
    description: string;
    occurred_on: string;
    amount_minor: string;
    period: 'current' | 'previous';
};

type PulseSignal = {
    category: { id: number | null; name: string };
    current_total_minor: string;
    previous_total_minor: string;
    change_minor: string;
    current_transaction_count: number;
    previous_transaction_count: number;
    evidence: PulseEvidence[];
};

type Pulse = {
    previous_period: Pick<Period, 'date_from' | 'date_to'>;
    previous_net_spending_minor: string;
    change_minor: string;
    percentage_change: number | null;
    daily_net_spending: {
        day: number;
        current_minor: string | null;
        previous_minor: string | null;
    }[];
    signals: PulseSignal[];
};

type Briefing = {
    currency: Currency;
    period: Period;
    coverage: {
        date_from: string;
        date_to: string;
        transaction_count: number;
        source: RecordedCoverageSource;
    };
    summary: Summary;
    pulse: Pulse | null;
    input_request: { transaction_count: number } | null;
};

type DebtSummaryAmounts = {
    owed_minor: string;
    receivable_minor: string;
    outgoing_target_minor: string;
    incoming_target_minor: string;
    payments_made_minor: string;
    payments_received_minor: string;
};
type HomeProps = {
    debt_summary: {
        adjustments: { id: number; name: string }[];
        target_month: string;
        PEN: DebtSummaryAmounts;
        USD: DebtSummaryAmounts;
    };
    budget_snapshots: (SpendingTotals &
        ChartAmounts & {
            currency: Currency;
            unpaid_minor: string;
            planned_minor: string;
            available_minor: string | null;
            categories: { name: string; available_minor: string }[];
        })[];
    upcoming_bills: {
        plan_id: number;
        name: string;
        currency: Currency;
        amount_minor: string;
        due_on: string;
        status: string;
    }[];
    currency_filter: Currency | null;
    period: Period;
    primary: Briefing | null;
    secondary: Briefing | null;
    today: string;
};

type SummaryItem = {
    label: string;
    value: keyof Summary;
    focus: 'net_spending' | 'income' | 'savings';
    note: string;
    icon: typeof CircleDollarSign;
};

const summaryItems: SummaryItem[] = [
    {
        label: 'Net spending',
        value: 'net_spending_minor',
        focus: 'net_spending',
        note: 'Spending less refunds',
        icon: CircleDollarSign,
    },
    {
        label: 'Income',
        value: 'income_minor',
        focus: 'income',
        note: 'Recorded this period',
        icon: Landmark,
    },
    {
        label: 'Moved to savings',
        value: 'moved_to_savings_minor',
        focus: 'savings',
        note: 'Transfers less withdrawals',
        icon: PiggyBank,
    },
];

function homeReportingHref({
    currencyFilter,
    selection,
}: {
    currencyFilter: Currency | null;
    selection: ReportingPeriodSelection;
}): string {
    return home.url({ query: reportingQuery(currencyFilter, selection) });
}

function shortDate(date: string): string {
    return formatContextualDate(date);
}

function oneBasedDayWithinPeriod(dateFrom: string, date: string): number {
    const millisecondsPerDay = 24 * 60 * 60 * 1000;

    return (
        Math.round(
            (Date.parse(`${date}T00:00:00Z`) -
                Date.parse(`${dateFrom}T00:00:00Z`)) /
                millisecondsPerDay,
        ) + 1
    );
}

function coverageText(briefing: Briefing): string {
    if (briefing.coverage.transaction_count === 0) {
        return formatDateRange(
            briefing.coverage.date_from,
            briefing.coverage.date_to,
        );
    }

    const transactionLabel =
        briefing.coverage.transaction_count === 1
            ? 'Transaction'
            : 'Transactions';

    return `${formatDateRange(briefing.coverage.date_from, briefing.coverage.date_to)} · ${briefing.coverage.transaction_count} ${transactionLabel}`;
}

function absoluteAmount(amount: string): string {
    return amount.startsWith('-') ? amount.slice(1) : amount;
}

function periodReference(period: Period): string {
    return period.unit === 'month' ? 'this month' : 'this period';
}

function transactionCount(count: number): string {
    return `${count} ${count === 1 ? 'Transaction' : 'Transactions'}`;
}

function spendingChangeDescription(briefing: Briefing): string {
    const pulse = briefing.pulse;

    if (pulse === null || pulse.change_minor === '0') {
        return `unchanged from ${pulse === null ? 'the previous period' : formatDateRange(pulse.previous_period.date_from, pulse.previous_period.date_to)}`;
    }

    const changedDown = pulse.change_minor.startsWith('-');

    return `${formatMinorUnits(absoluteAmount(pulse.change_minor), briefing.currency)} ${changedDown ? 'lower' : 'higher'} than ${formatDateRange(pulse.previous_period.date_from, pulse.previous_period.date_to)}`;
}

function percentageChangeLabel(briefing: Briefing): string {
    const percentageChange = briefing.pulse?.percentage_change;

    if (percentageChange === null || percentageChange === undefined) {
        return 'No prior baseline';
    }

    return `${percentageChange > 0 ? '+' : ''}${percentageChange}%`;
}

function SpendingComparisonChart({
    briefings,
    today,
}: {
    briefings: Briefing[];
    today: string;
}) {
    const primary = briefings[0];
    const primaryPulse = primary?.pulse;

    if (primary === undefined || primaryPulse === null) {
        return null;
    }

    const series = briefings.flatMap((briefing) => [
        {
            key: `${briefing.currency}_current`,
            label: `${briefing.currency} · Current`,
            currency: briefing.currency,
            previous: false,
        },
        {
            key: `${briefing.currency}_previous`,
            label: `${briefing.currency} · Previous`,
            currency: briefing.currency,
            previous: true,
        },
    ]);
    const chartConfig = Object.fromEntries(
        series.map((item) => [
            item.key,
            {
                label: item.label,
                color:
                    item.currency === 'PEN'
                        ? 'var(--chart-1)'
                        : 'var(--chart-2)',
            },
        ]),
    ) satisfies ChartConfig;
    const chartData = primaryPulse.daily_net_spending.map((primaryPoint) => {
        const point: Record<string, number | null> = {
            day: primaryPoint.day,
        };

        briefings.forEach((briefing) => {
            const briefingPoint = briefing.pulse?.daily_net_spending.find(
                (candidate) => candidate.day === primaryPoint.day,
            );
            point[`${briefing.currency}_current`] =
                briefingPoint?.current_minor == null
                    ? null
                    : Number(briefingPoint.current_minor) / 100;
            point[`${briefing.currency}_previous`] =
                briefingPoint?.previous_minor == null
                    ? null
                    : Number(briefingPoint.previous_minor) / 100;
        });

        return point;
    });
    const hasFutureDates =
        primary.period.date_from <= today && today < primary.period.date_to;
    const todayLabel = shortDate(today);
    const chartDescription = `Cumulative Net Spending in ${formatReportingPeriod(primary.period)} compared with ${formatDateRange(primaryPulse.previous_period.date_from, primaryPulse.previous_period.date_to)} for ${briefings.map((briefing) => briefing.currency).join(' and ')}`;

    return (
        <ChartContainer
            config={chartConfig}
            className="h-64 w-full max-w-full min-w-0 md:h-72 xl:aspect-auto xl:h-auto xl:min-h-40 xl:flex-1"
            role="img"
            aria-label={
                hasFutureDates
                    ? `${chartDescription}. Observed through ${todayLabel}; future dates have no values.`
                    : chartDescription
            }
            data-test="home-spending-chart"
        >
            <LineChart
                accessibilityLayer
                data={chartData}
                margin={{ left: -12, right: 12, top: 12, bottom: 0 }}
            >
                <CartesianGrid vertical={false} />
                <ReferenceLine y={0} stroke="var(--border)" />
                {hasFutureDates && (
                    <ReferenceLine
                        x={oneBasedDayWithinPeriod(
                            primary.period.date_from,
                            today,
                        )}
                        stroke="var(--muted-foreground)"
                        strokeDasharray="3 4"
                        strokeOpacity={0.55}
                        label={{
                            value: 'Today',
                            position: 'insideTopRight',
                            fill: 'var(--muted-foreground)',
                            fontSize: 11,
                        }}
                        shape={(line) => (
                            <line
                                {...line}
                                className="recharts-reference-line-line"
                                aria-label={`Today, ${todayLabel}. Observed data ends here.`}
                                data-test="home-today-marker"
                            />
                        )}
                    />
                )}
                <XAxis
                    dataKey="day"
                    tickLine={false}
                    axisLine={false}
                    tickMargin={8}
                    interval="preserveStartEnd"
                    minTickGap={24}
                    tickFormatter={(day: number) =>
                        day === 0 ? '' : `Day ${day}`
                    }
                />
                <YAxis
                    tickLine={false}
                    axisLine={false}
                    width={56}
                    tickFormatter={(value: number) =>
                        new Intl.NumberFormat('en', {
                            notation: 'compact',
                            maximumFractionDigits: 1,
                        }).format(value)
                    }
                />
                <ChartTooltip
                    content={
                        <ChartTooltipContent
                            config={chartConfig}
                            formatLabel={(day) => `Day ${day}`}
                            formatValue={(value, name) =>
                                formatMinorUnits(
                                    String(Math.round(Number(value) * 100)),
                                    String(name).startsWith('USD')
                                        ? 'USD'
                                        : 'PEN',
                                )
                            }
                        />
                    }
                />
                <ChartLegend
                    content={
                        <ChartLegendContent
                            config={chartConfig}
                            className="flex-wrap"
                        />
                    }
                />
                {series.map((item) => (
                    <Line
                        key={item.key}
                        dataKey={item.key}
                        type="monotone"
                        stroke={`var(--color-${item.key})`}
                        strokeDasharray={item.previous ? '4 5' : undefined}
                        strokeOpacity={item.previous ? 0.65 : 1}
                        strokeWidth={item.previous ? 1.5 : 2.5}
                        dot={false}
                        isAnimationActive={false}
                        connectNulls={false}
                    />
                ))}
            </LineChart>
        </ChartContainer>
    );
}

function SpendingSnapshot({ briefings }: { briefings: Briefing[] }) {
    return (
        <div className="flex flex-col gap-3">
            <dl className="grid grid-cols-1 divide-y border-y sm:grid-cols-3 sm:divide-x sm:divide-y-0">
                {summaryItems.map((item, index) => {
                    const Icon = item.icon;

                    return (
                        <div
                            key={item.label}
                            className="grid gap-1 px-4 py-4 first:pl-0 last:pr-0"
                        >
                            <dt className="flex items-center gap-2 type-meta">
                                <Icon className="size-3.5" />
                                {item.label}
                            </dt>
                            <dd className="flex flex-wrap items-baseline gap-x-1 text-xl font-semibold tracking-tight tabular-nums">
                                {briefings.map((briefing, briefingIndex) => (
                                    <span key={briefing.currency}>
                                        {briefingIndex > 0 && (
                                            <span className="mr-1 text-muted-foreground">
                                                +
                                            </span>
                                        )}
                                        <Link
                                            href={periodBreakdownUrl({
                                                currency: briefing.currency,
                                                period: briefing.period,
                                                focus: item.focus,
                                            })}
                                            data-test={
                                                index === 0 &&
                                                briefingIndex === 0
                                                    ? 'home-net-spending'
                                                    : `home-${briefing.currency.toLowerCase()}-${item.focus.replaceAll('_', '-')}`
                                            }
                                            className="rounded-sm hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-hidden"
                                        >
                                            {formatMinorUnits(
                                                briefing.summary[item.value],
                                                briefing.currency,
                                            )}
                                        </Link>
                                    </span>
                                ))}
                            </dd>
                            <dd className="type-meta">{item.note}</dd>
                        </div>
                    );
                })}
            </dl>
            <div
                className="flex flex-wrap gap-x-4 gap-y-1 empty:hidden"
                data-test="home-period-debt-payments"
            >
                {briefings
                    .filter(
                        ({ summary }) =>
                            summary.debt_payments_made_minor !== '0' ||
                            summary.debt_payments_received_minor !== '0',
                    )
                    .map((briefing) => (
                        <p key={briefing.currency} className="type-meta">
                            {briefing.currency} debt payments in selected period
                            · Made{' '}
                            {formatMinorUnits(
                                briefing.summary.debt_payments_made_minor,
                                briefing.currency,
                            )}{' '}
                            · Collected{' '}
                            {formatMinorUnits(
                                briefing.summary.debt_payments_received_minor,
                                briefing.currency,
                            )}
                        </p>
                    ))}
            </div>
        </div>
    );
}

function ReviewPrompt({ briefing }: { briefing: Briefing }) {
    if (briefing.input_request === null) {
        return null;
    }

    return (
        <div className="flex flex-wrap items-center justify-between gap-2 border-t pt-3">
            <p className="type-meta">
                {transactionCount(briefing.input_request.transaction_count)}{' '}
                {briefing.input_request.transaction_count === 1
                    ? 'needs'
                    : 'need'}{' '}
                review.
            </p>
            <Button asChild variant="link" size="sm" className="px-0">
                <Link
                    href={periodBreakdownUrl({
                        currency: briefing.currency,
                        period: briefing.period,
                        attention: true,
                    })}
                    data-test={`home-${briefing.currency.toLowerCase()}-input-request`}
                >
                    <span>Review Transactions</span>
                    <ArrowRight data-icon="inline-end" />
                </Link>
            </Button>
        </div>
    );
}

function useBudget(props: HomeProps, briefings: Briefing[]) {
    const [choice, setChoice] = useState<string | null>(null);
    const budgets = props.budget_snapshots;
    const budget =
        budgets.find((b) => b.currency === choice) ??
        budgets.find((b) => b.limit_minor !== null) ??
        budgets.find((b) => b.currency === briefings[0]?.currency) ??
        budgets[0];

    return { budget, budgets, setChoice };
}

function BudgetCurrencies({
    selection,
}: {
    selection: ReturnType<typeof useBudget>;
}) {
    const { budget, budgets, setChoice } = selection;

    return budgets.length > 1 ? (
        <Tabs value={budget.currency} onValueChange={setChoice}>
            <TabsList aria-label="Budget currency">
                {budgets.map((item) => (
                    <TabsTrigger key={item.currency} value={item.currency}>
                        {item.currency}
                    </TabsTrigger>
                ))}
            </TabsList>
        </Tabs>
    ) : null;
}

function BudgetPanel({
    props,
    briefings,
    selection,
}: {
    props: HomeProps;
    briefings: Briefing[];
    selection: ReturnType<typeof useBudget>;
}) {
    const { budget } = selection;
    const over = budget.categories.filter(
        (c) => BigInt(c.available_minor) < 0n,
    ).length;
    const { currency } = budget;
    const limit = BigInt(budget.limit_minor ?? 0);
    const available = BigInt(budget.available_minor ?? 0);
    const money = (amount: string) => formatMinorUnits(amount, currency);
    const percent = (amount: string) =>
        limit > 0n
            ? Math.max(
                  0,
                  Math.min(
                      100,
                      Number((BigInt(amount) * 10000n) / limit) / 100,
                  ),
              )
            : 0;
    const bills = props.upcoming_bills.filter((b) => b.currency === currency);

    return (
        <Card
            data-test="home-budget"
            className="min-h-0 min-w-0 gap-3 overflow-hidden py-4"
        >
            <CardHeader className="flex-row flex-wrap items-center justify-between gap-2 px-5">
                <CardTitle>Budget</CardTitle>
                <BudgetCurrencies selection={selection} />
                <Link
                    className="flex items-center gap-1 text-sm font-medium hover:underline"
                    href={budgetsIndex({
                        query: reportingQuery(
                            currency,
                            reportingSelection(props.period),
                        ),
                    })}
                >
                    View budgets <ArrowRight className="size-4" />
                </Link>
            </CardHeader>
            <CardContent className="grid min-h-0 gap-4 overflow-auto px-5">
                {budget.available_minor === null ? (
                    <p className="type-subtitle">
                        No budget configured for {currency}.
                    </p>
                ) : (
                    <section className="grid gap-2">
                        <div className="flex flex-wrap items-baseline justify-between gap-2">
                            <h3
                                className={
                                    available < 0n
                                        ? 'text-2xl font-semibold text-destructive'
                                        : 'text-2xl font-semibold'
                                }
                            >
                                {money(
                                    String(
                                        available < 0n ? -available : available,
                                    ),
                                )}{' '}
                                {available < 0n
                                    ? 'over'
                                    : props.period.date_to < props.today
                                      ? 'under budget'
                                      : 'left'}
                            </h3>
                            <span className="type-meta">
                                of {money(String(limit))}
                            </span>
                        </div>
                        <div
                            aria-hidden
                            className="flex h-2.5 overflow-hidden rounded-full bg-muted"
                        >
                            <div
                                className="shrink-0 bg-chart-2"
                                style={{
                                    width: percent(budget.actual_minor) + '%',
                                }}
                            />
                            <div
                                className="shrink-0"
                                style={{
                                    width: percent(budget.planned_minor) + '%',
                                    background:
                                        'repeating-linear-gradient(-45deg,var(--chart-2) 0 2px,transparent 2px 4px)',
                                }}
                            />
                        </div>
                        <div className="flex flex-wrap justify-between gap-1 type-subtitle">
                            <span>{money(budget.actual_minor)} spent</span>
                            {props.period.date_to < props.today ? (
                                budget.unpaid_minor !== '0' && (
                                    <span>
                                        {money(budget.unpaid_minor)} unpaid at
                                        close
                                    </span>
                                )
                            ) : (
                                <span>
                                    {money(budget.planned_minor)} reserved
                                </span>
                            )}
                        </div>
                        {over > 0 && (
                            <p className="type-meta text-destructive">
                                {over} {over === 1 ? 'category' : 'categories'}{' '}
                                over limit
                            </p>
                        )}
                    </section>
                )}
                <SpendingSummary
                    amounts={budget}
                    currency={currency}
                    period={props.period}
                />
                {budget.categories.length > 0 && (
                    <div className="divide-y border-y">
                        {budget.categories.slice(0, 3).map((c) => {
                            const left = BigInt(c.available_minor);

                            return (
                                <div
                                    key={c.name}
                                    className="flex items-center justify-between gap-3 py-2 text-sm"
                                >
                                    <span
                                        className="truncate font-medium"
                                        title={c.name}
                                    >
                                        {c.name}
                                    </span>
                                    <span
                                        className={
                                            left < 0n
                                                ? 'shrink-0 font-semibold text-destructive'
                                                : 'shrink-0 text-muted-foreground'
                                        }
                                    >
                                        {money(
                                            String(left < 0n ? -left : left),
                                        )}{' '}
                                        {left < 0n ? 'over' : 'left'}
                                    </span>
                                </div>
                            );
                        })}
                    </div>
                )}
                <section className="grid gap-2" data-test="home-upcoming">
                    <div className="flex flex-wrap items-center justify-between gap-1">
                        <h3 className="type-section-title">Upcoming bills</h3>
                        <Link
                            className="text-sm hover:underline"
                            href={yearlyPaymentsIndex()}
                        >
                            Manage bills
                        </Link>
                    </div>
                    {bills.length === 0 ? (
                        <p className="type-subtitle">
                            No bills due in the next 90 days.
                        </p>
                    ) : (
                        bills.slice(0, 4).map((bill, i) => (
                            <div
                                key={i}
                                className="flex items-center gap-3 text-sm"
                            >
                                <span className="shrink-0 rounded-md bg-muted px-2 py-1 text-xs font-medium">
                                    {formatContextualDate(bill.due_on)}
                                </span>
                                <span className="flex-1 truncate font-medium">
                                    {bill.name}
                                </span>
                                {bill.status === 'overdue' && (
                                    <Badge variant="destructive">Overdue</Badge>
                                )}
                                <span className="tabular-nums">
                                    {formatMinorUnits(
                                        bill.amount_minor,
                                        bill.currency,
                                    )}
                                </span>
                            </div>
                        ))
                    )}
                    {bills.length > 4 && (
                        <Link
                            className="type-meta hover:underline"
                            href={yearlyPaymentsIndex({
                                query: { tab: 'bills' },
                            })}
                        >
                            View all {bills.length} bills
                        </Link>
                    )}
                </section>
                {briefings
                    .filter((b) => b.currency === currency)
                    .map((b) => (
                        <ReviewPrompt key={b.currency} briefing={b} />
                    ))}
            </CardContent>
        </Card>
    );
}

function subscribeChart(notify: () => void) {
    window.addEventListener('home-spending-chart', notify);

    return () => window.removeEventListener('home-spending-chart', notify);
}

function HomeBriefing({
    selection,
    briefings,
    today,
    debtSummary,
    currencyFilter,
    props,
}: {
    briefings: Briefing[];
    today: string;
    selection: ReturnType<typeof useBudget>;
    debtSummary: HomeProps['debt_summary'];
    currencyFilter: Currency | null;
    props: HomeProps;
}) {
    const mode = useSyncExternalStore(
        subscribeChart,
        () => sessionStorage.getItem('home-spending-chart') ?? 'all',
        () => 'all',
    );
    const primary = briefings[0];
    const pulse = primary?.pulse;

    if (primary === undefined || pulse === null) {
        return null;
    }

    const changedDown = pulse.change_minor.startsWith('-');
    const hasChange = pulse.change_minor !== '0';
    const headlineSignal = hasChange
        ? (pulse.signals.find(
              (signal) => signal.change_minor.startsWith('-') === changedDown,
          ) ?? null)
        : null;
    const headline =
        briefings.length > 1
            ? `See how Net Spending changed ${periodReference(primary.period)}.`
            : headlineSignal === null
              ? `Net Spending is steady ${periodReference(primary.period)}.`
              : `${headlineSignal.category.name} is driving the change ${periodReference(primary.period)}.`;

    return (
        <div className="grid min-h-0 min-w-0 flex-1 gap-4 xl:grid-cols-[minmax(36rem,1.4fr)_minmax(20rem,0.8fr)] xl:grid-rows-[minmax(0,1fr)_auto]">
            <Card
                className="min-h-0 min-w-0 gap-0 overflow-hidden py-0 xl:row-span-2"
                data-test="home-overview-card"
            >
                <CardContent className="flex min-h-0 min-w-0 flex-1 flex-col gap-4 p-4 sm:p-6">
                    <section className="grid gap-3">
                        <div className="grid gap-2">
                            <p className="type-meta tracking-widest uppercase">
                                Your money, in a minute
                            </p>
                            <h2 className="max-w-2xl type-page-title">
                                {headline}
                            </h2>
                            <div className="flex flex-wrap gap-x-5 gap-y-1 type-subtitle">
                                {briefings.map((briefing) => (
                                    <p key={briefing.currency}>
                                        <span className="font-medium text-foreground">
                                            {briefing.currency}
                                        </span>{' '}
                                        is {spendingChangeDescription(briefing)}
                                        .
                                    </p>
                                ))}
                            </div>
                        </div>
                    </section>

                    <SpendingSnapshot briefings={briefings} />

                    <section className="flex min-h-0 min-w-0 flex-1 flex-col gap-3">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <Tabs
                                value={mode}
                                onValueChange={(value) => {
                                    sessionStorage.setItem(
                                        'home-spending-chart',
                                        value,
                                    );
                                    window.dispatchEvent(
                                        new Event('home-spending-chart'),
                                    );
                                }}
                            >
                                <TabsList aria-label="Spending chart">
                                    <TabsTrigger value="all">
                                        All spending
                                    </TabsTrigger>
                                    <TabsTrigger value="budgeted">
                                        Budgeted
                                    </TabsTrigger>
                                </TabsList>
                            </Tabs>
                            {mode === 'budgeted' && (
                                <BudgetCurrencies selection={selection} />
                            )}
                        </div>
                        {mode === 'budgeted' ? (
                            selection.budget.limit_minor === null ? (
                                <p className="type-subtitle">
                                    No budget configured for{' '}
                                    {selection.budget.currency}.
                                </p>
                            ) : (
                                <BudgetChart
                                    amounts={selection.budget}
                                    currency={selection.budget.currency}
                                    period={props.period}
                                    today={today}
                                />
                            )
                        ) : (
                            <>
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                    <div>
                                        <h3 className="type-section-title">
                                            Cumulative Net Spending
                                        </h3>
                                        <p className="type-subtitle">
                                            {formatReportingPeriod(
                                                primary.period,
                                            )}{' '}
                                            compared with{' '}
                                            {formatDateRange(
                                                pulse.previous_period.date_from,
                                                pulse.previous_period.date_to,
                                            )}
                                        </p>
                                    </div>
                                    <div className="flex flex-wrap gap-2">
                                        {briefings.map((briefing) => (
                                            <Badge
                                                key={briefing.currency}
                                                variant="outline"
                                            >
                                                {briefings.length > 1 &&
                                                    `${briefing.currency} · `}
                                                {percentageChangeLabel(
                                                    briefing,
                                                )}{' '}
                                                vs previous
                                            </Badge>
                                        ))}
                                    </div>
                                </div>
                                <SpendingComparisonChart
                                    briefings={briefings}
                                    today={today}
                                />
                            </>
                        )}
                    </section>
                </CardContent>
                {briefings[0] !== undefined && (
                    <CardFooter
                        className="grid shrink-0 items-start gap-2 border-t p-4 type-meta"
                        data-test="home-coverage-panel"
                    >
                        <div className="flex flex-wrap gap-x-4 gap-y-1">
                            {briefings.map((briefing, index) => (
                                <Link
                                    key={briefing.currency}
                                    href={periodBreakdownUrl({
                                        currency: briefing.currency,
                                        period: briefing.period,
                                    })}
                                    data-test={
                                        index === 0
                                            ? 'home-coverage'
                                            : `home-${briefing.currency.toLowerCase()}-coverage`
                                    }
                                    className="rounded-sm hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-hidden"
                                >
                                    <span className="font-medium text-foreground">
                                        {briefing.currency}
                                    </span>{' '}
                                    {coverageText(briefing)}
                                </Link>
                            ))}
                        </div>
                        <SourceCoverage
                            source={briefings[0].coverage.source}
                            className="flex flex-wrap items-center gap-x-4 gap-y-1"
                            gmailMissingLabel="Gmail has not been checked"
                        />
                    </CardFooter>
                )}
            </Card>

            <BudgetPanel
                props={props}
                briefings={briefings}
                selection={selection}
            />
            <HomeDebtSummary
                summary={debtSummary}
                currencyFilter={currencyFilter}
            />
        </div>
    );
}

function HomeDebtSummary({
    summary,
    currencyFilter,
}: {
    summary: HomeProps['debt_summary'];
    currencyFilter: Currency | null;
}) {
    return (
        <Card
            className="min-w-0 shrink-0 gap-3 py-4"
            data-test="home-debt-summary"
        >
            <CardHeader className="flex-row items-center justify-between gap-2 px-4">
                <CardTitle>
                    <Link
                        href={debtsIndex.url()}
                        className="inline-flex items-center gap-2 underline-offset-4 hover:underline"
                    >
                        Debts <ArrowRight className="size-3.5" />
                    </Link>
                </CardTitle>
                <CardDescription>
                    {formatCompactMonthYear(`${summary.target_month}-01`)}
                </CardDescription>
            </CardHeader>
            <CardContent className="grid min-w-0 gap-3 px-4">
                {summary.adjustments.map((item) => (
                    <Link
                        key={item.id}
                        href={showDebt.url(item.id)}
                        className="text-sm underline"
                    >
                        Adjustment pending · {item.name}
                    </Link>
                ))}
                {(['PEN', 'USD'] as const)
                    .filter(
                        (currency) =>
                            !currencyFilter || currencyFilter === currency,
                    )
                    .map((currency) => (
                        <div
                            key={currency}
                            className="grid grid-cols-[2rem_minmax(0,1fr)] items-start gap-3"
                        >
                            <p className="type-meta font-medium">{currency}</p>
                            <dl className="grid grid-cols-2 gap-3">
                                {(
                                    [
                                        [
                                            'I owe',
                                            'owed_minor',
                                            'outgoing_target_minor',
                                            'Scheduled payments',
                                        ],
                                        [
                                            'Owed to me',
                                            'receivable_minor',
                                            'incoming_target_minor',
                                            'Scheduled collections',
                                        ],
                                    ] as const
                                ).map(
                                    ([label, balance, target, targetLabel]) => (
                                        <div key={balance} className="min-w-0">
                                            <dt className="type-meta text-muted-foreground">
                                                {label}
                                            </dt>
                                            <dd className="font-medium tabular-nums">
                                                {formatMinorUnits(
                                                    summary[currency][balance],
                                                    currency,
                                                )}
                                            </dd>
                                            <dd
                                                className="type-meta text-muted-foreground"
                                                aria-label={`${targetLabel}: ${formatMinorUnits(summary[currency][target], currency)}`}
                                            >
                                                {formatMinorUnits(
                                                    summary[currency][target],
                                                    currency,
                                                )}{' '}
                                                / month
                                            </dd>
                                        </div>
                                    ),
                                )}
                            </dl>
                        </div>
                    ))}
            </CardContent>
        </Card>
    );
}

function EmptyHome({ currency }: { currency: Currency | null }) {
    return (
        <Card className="border-dashed">
            <CardHeader className="items-center text-center">
                <CircleDollarSign className="size-8 text-muted-foreground" />
                <CardTitle>
                    {currency === null
                        ? 'No activity'
                        : `No ${currency} activity`}
                </CardTitle>
                <CardDescription>
                    Import a recent statement first. You will check exceptions,
                    confirm it, and open the resulting Breakdown.
                </CardDescription>
            </CardHeader>
            <CardFooter className="justify-center">
                <Button asChild>
                    <Link href={createStatementImport()}>
                        Import a recent statement
                    </Link>
                </Button>
            </CardFooter>
        </Card>
    );
}

function HomeContextBar({ props }: { props: HomeProps }) {
    return (
        <div className="shrink-0" data-test="home-context-bar">
            <CurrencyFilter
                value={props.currency_filter}
                options={[
                    {
                        value: null,
                        label: 'All',
                        testId: 'reporting-currency-all',
                    },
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
                href={(currencyFilter) =>
                    homeReportingHref({
                        currencyFilter,
                        selection: reportingSelection(props.period),
                    })
                }
            />
        </div>
    );
}

export default function Home(props: HomeProps) {
    const briefings = [props.primary, props.secondary].filter(
        (briefing): briefing is Briefing => briefing !== null,
    );

    const selection = useBudget(props, briefings);

    return (
        <>
            <Head title="Home" />

            <main className="flex min-h-0 min-w-0 flex-1 flex-col gap-4 p-4 md:p-6 xl:overflow-hidden">
                <HomeContextBar props={props} />
                {briefings.length === 0 ? (
                    <div className="grid min-w-0 items-start gap-4 xl:grid-cols-[minmax(0,1.4fr)_minmax(20rem,0.8fr)]">
                        <EmptyHome currency={props.currency_filter} />
                        <div className="flex min-w-0 flex-col gap-4">
                            <HomeDebtSummary
                                summary={props.debt_summary}
                                currencyFilter={props.currency_filter}
                            />
                            <BudgetPanel
                                props={props}
                                briefings={briefings}
                                selection={selection}
                            />
                        </div>
                    </div>
                ) : (
                    <HomeBriefing
                        selection={selection}
                        briefings={briefings}
                        today={props.today}
                        debtSummary={props.debt_summary}
                        currencyFilter={props.currency_filter}
                        props={props}
                    />
                )}
            </main>
        </>
    );
}

Home.layout = (props: HomeProps) => ({
    breadcrumbs: [
        {
            title: 'Home',
            href: home({
                query: reportingQuery(
                    props.currency_filter,
                    reportingSelection(props.period),
                ),
            }),
        },
    ],
    headerActions: (
        <PeriodControls
            period={props.period}
            today={props.today}
            href={(selection) =>
                homeReportingHref({
                    currencyFilter: props.currency_filter,
                    selection,
                })
            }
        />
    ),
    viewportConstrained: true,
});
