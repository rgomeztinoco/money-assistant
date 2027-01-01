import { Link, router, usePage } from '@inertiajs/react';
import { Form, Head } from '@inertiajs/react';
import {
    CalendarDays,
    MoreHorizontal,
    Plus,
    SlidersHorizontal,
    X,
} from 'lucide-react';
import { useState } from 'react';
import {
    Bar,
    BarChart,
    CartesianGrid,
    LabelList,
    Text,
    XAxis,
    YAxis,
} from 'recharts';
import {
    index as debtsIndex,
    show as showDebt,
} from '@/actions/App/Http/Controllers/DebtController';
import { update as saveRate } from '@/actions/App/Http/Controllers/PlanningExchangeRateController';
import { update as changeState } from '@/actions/App/Http/Controllers/YearlyPaymentStateController';
import type { CategoryPickerOption } from '@/components/category-picker';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    ChartContainer,
    ChartTooltip,
    ChartTooltipContent,
} from '@/components/ui/chart';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Empty,
    EmptyHeader,
    EmptyDescription,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import { Field, FieldGroup, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { PaymentEditor } from '@/components/yearly-payment-editor';
import { formatContextualDate } from '@/lib/date-presentation';
import { formatMinorUnits } from '@/lib/format-minor-units';
import { cn } from '@/lib/utils';
import { index } from '@/routes/yearly_payments';
import type { Currency } from '@/types';
import type { Occurrence } from '@/types/yearly-payment';
import type { YearlyPayment, YearlyPaymentPlan } from '@/types/yearly-payment';
import { Bills } from './bills';

function PaymentList({
    payments,
    active,
    onEdit,
}: {
    payments: YearlyPayment[];
    active: boolean;
    onEdit: (payment: YearlyPayment) => void;
}) {
    if (payments.length === 0) {
        return (
            <Empty>
                <EmptyHeader>
                    <EmptyMedia variant="icon">
                        <CalendarDays />
                    </EmptyMedia>
                    <EmptyTitle>
                        {active
                            ? 'No active commitments'
                            : 'No paused commitments'}
                    </EmptyTitle>
                    {active && (
                        <EmptyDescription>
                            Mark a spending transaction as recurring, or add one
                            here.
                        </EmptyDescription>
                    )}
                </EmptyHeader>
            </Empty>
        );
    }

    return (
        <div
            className="min-h-0 flex-1 overflow-auto [&>[data-slot=table-container]]:overflow-visible"
            data-test="yearly-payments-scroll"
        >
            <Table className="min-w-[30rem] table-fixed">
                <TableHeader className="sticky top-0 bg-card">
                    <TableRow>
                        <TableHead>Commitment</TableHead>
                        <TableHead className="w-20">Due</TableHead>
                        <TableHead className="w-44 text-right">
                            Amount
                        </TableHead>
                        <TableHead className="w-12">
                            <span className="sr-only">Actions</span>
                        </TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {payments.map((payment) => (
                        <TableRow key={payment.id}>
                            <TableCell>
                                <button
                                    type="button"
                                    className="block max-w-full truncate text-left font-medium underline-offset-4 hover:underline"
                                    title={payment.name}
                                    aria-label={`Edit ${payment.name}`}
                                    onClick={() => onEdit(payment)}
                                >
                                    {payment.name}
                                </button>
                                <p className="type-meta text-muted-foreground capitalize">
                                    {payment.frequency}
                                </p>
                                {payment.debt_id && (
                                    <Link
                                        className="block type-meta underline"
                                        href={showDebt.url(payment.debt_id)}
                                    >
                                        {payment.adjustment_pending
                                            ? 'Review repayment plan'
                                            : payment.incoming
                                              ? 'View collection plan'
                                              : 'View debt'}
                                    </Link>
                                )}
                                {!payment.incoming &&
                                    (!payment.category_id ||
                                        !(
                                            payment.first_due_on ||
                                            payment.due_month_day
                                        )) && (
                                        <p className="type-meta whitespace-normal text-muted-foreground">
                                            Add{' '}
                                            {[
                                                !payment.category_id
                                                    ? 'category'
                                                    : null,
                                                !(
                                                    payment.first_due_on ||
                                                    payment.due_month_day
                                                )
                                                    ? 'date'
                                                    : null,
                                            ]
                                                .filter(Boolean)
                                                .join(' and ')}{' '}
                                            to budget
                                        </p>
                                    )}
                            </TableCell>
                            <TableCell className="text-muted-foreground">
                                {payment.next_due_on
                                    ? formatContextualDate(payment.next_due_on)
                                    : '—'}
                            </TableCell>
                            <TableCell
                                data-test="yearly-payment-target"
                                className="text-right wrap-anywhere whitespace-normal tabular-nums"
                            >
                                {formatMinorUnits(
                                    payment.target_minor,
                                    payment.currency,
                                )}
                                {BigInt(payment.cushion_minor) > 0n && (
                                    <p className="type-meta text-muted-foreground">
                                        {`Includes ${formatMinorUnits(payment.cushion_minor, payment.currency)} cushion`}
                                    </p>
                                )}
                            </TableCell>
                            <TableCell className="text-right">
                                <Form
                                    {...changeState.form(payment.id)}
                                    options={{
                                        preserveScroll: true,
                                        preserveState: true,
                                    }}
                                >
                                    {({ processing, submit }) => (
                                        <>
                                            <input
                                                type="hidden"
                                                name="is_active"
                                                value={active ? '0' : '1'}
                                            />
                                            <DropdownMenu>
                                                <DropdownMenuTrigger asChild>
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        aria-label={`Actions for ${payment.name}`}
                                                        disabled={processing}
                                                    >
                                                        {processing ? (
                                                            <Spinner />
                                                        ) : (
                                                            <MoreHorizontal />
                                                        )}
                                                    </Button>
                                                </DropdownMenuTrigger>
                                                <DropdownMenuContent align="end">
                                                    <DropdownMenuGroup>
                                                        <DropdownMenuItem
                                                            onSelect={() =>
                                                                onEdit(payment)
                                                            }
                                                        >
                                                            Edit
                                                        </DropdownMenuItem>
                                                        {!payment.debt_id &&
                                                            payment.first_due_on && (
                                                                <DropdownMenuItem
                                                                    onSelect={() =>
                                                                        router.visit(
                                                                            debtsIndex.url(
                                                                                {
                                                                                    query: {
                                                                                        plan: payment.id,
                                                                                    },
                                                                                },
                                                                            ),
                                                                        )
                                                                    }
                                                                >
                                                                    Link to debt
                                                                </DropdownMenuItem>
                                                            )}
                                                        <DropdownMenuItem
                                                            onSelect={() =>
                                                                submit()
                                                            }
                                                            disabled={
                                                                processing
                                                            }
                                                            aria-label={`${active ? 'Pause' : 'Resume'} ${payment.name}`}
                                                        >
                                                            {active
                                                                ? 'Pause'
                                                                : 'Resume'}
                                                        </DropdownMenuItem>
                                                    </DropdownMenuGroup>
                                                </DropdownMenuContent>
                                            </DropdownMenu>
                                        </>
                                    )}
                                </Form>
                            </TableCell>
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
        </div>
    );
}

const costChartConfig = {
    relative: { label: 'Yearly target', color: 'var(--chart-2)' },
};

function AnnualCosts({ payments }: { payments: YearlyPayment[] }) {
    const [currency, setCurrency] = useState<Currency>(
        payments.some((payment) => payment.currency === 'USD') &&
            !payments.some((payment) => payment.currency === 'PEN')
            ? 'USD'
            : 'PEN',
    );
    const largest = payments
        .filter((payment) => payment.currency === currency)
        .sort((a, b) =>
            BigInt(a.target_minor) > BigInt(b.target_minor)
                ? -1
                : BigInt(a.target_minor) < BigInt(b.target_minor)
                  ? 1
                  : a.id - b.id,
        )
        .slice(0, 5);
    const maximum = BigInt(largest[0]?.target_minor ?? '1') || 1n;
    const data = largest.map((payment) => ({
        id: String(payment.id),
        name: payment.name,
        amount: formatMinorUnits(payment.target_minor, currency),
        relative:
            Number((BigInt(payment.target_minor) * 10000n) / maximum) / 100,
    }));

    const amountLabelWidth =
        Math.max(0, ...data.map((payment) => payment.amount.length)) * 7 + 12;

    return (
        <Card className="order-3 min-w-0 gap-3 xl:order-none">
            <CardHeader className="flex-row items-center justify-between gap-3">
                <CardTitle>Largest annual costs</CardTitle>
                <Tabs
                    value={currency}
                    onValueChange={(value) => setCurrency(value as Currency)}
                >
                    <TabsList aria-label="Annual costs currency">
                        <TabsTrigger value="PEN">PEN</TabsTrigger>
                        <TabsTrigger value="USD">USD</TabsTrigger>
                    </TabsList>
                </Tabs>
            </CardHeader>
            <CardContent>
                {largest.length ? (
                    <>
                        <ChartContainer
                            config={costChartConfig}
                            className="aspect-auto w-full"
                            style={{
                                height: Math.max(64, largest.length * 44 + 12),
                            }}
                            aria-label={`Largest annual costs in ${currency}`}
                        >
                            <BarChart
                                accessibilityLayer
                                data={data}
                                layout="vertical"
                                margin={{
                                    left: 0,
                                    right: amountLabelWidth,
                                    top: 12,
                                    bottom: 0,
                                }}
                            >
                                <XAxis type="number" hide domain={[0, 100]} />
                                <CartesianGrid horizontal={false} />
                                <YAxis type="category" dataKey="id" hide />
                                <ChartTooltip
                                    cursor={false}
                                    content={(props) => {
                                        const payment = largest.find(
                                            (payment) =>
                                                String(payment.id) ===
                                                String(props.label),
                                        );

                                        return (
                                            <ChartTooltipContent
                                                active={props.active}
                                                payload={props.payload}
                                                label={props.label}
                                                config={costChartConfig}
                                                formatLabel={() =>
                                                    payment?.name
                                                }
                                                formatValue={() =>
                                                    payment
                                                        ? formatMinorUnits(
                                                              payment.target_minor,
                                                              currency,
                                                          )
                                                        : ''
                                                }
                                            />
                                        );
                                    }}
                                />
                                <Bar
                                    dataKey="relative"
                                    fill="var(--color-relative)"
                                    radius={4}
                                    maxBarSize={16}
                                    minPointSize={2}
                                    isAnimationActive={false}
                                >
                                    <LabelList
                                        dataKey="name"
                                        content={({
                                            viewBox,
                                            parentViewBox,
                                            value,
                                        }) => {
                                            if (
                                                !viewBox ||
                                                !('width' in viewBox)
                                            ) {
                                                return null;
                                            }

                                            const x = Number(viewBox.x);
                                            const y = Number(viewBox.y);
                                            const labelWidth =
                                                parentViewBox &&
                                                'width' in parentViewBox
                                                    ? Number(
                                                          parentViewBox.width,
                                                      )
                                                    : 140;

                                            return (
                                                <Text
                                                    x={x}
                                                    y={y - 6}
                                                    verticalAnchor="end"
                                                    width={labelWidth}
                                                    maxLines={1}
                                                    breakAll
                                                    className="fill-foreground"
                                                    fontSize={12}
                                                >
                                                    {String(value ?? '')}
                                                </Text>
                                            );
                                        }}
                                    />
                                    <LabelList
                                        dataKey="amount"
                                        position="right"
                                        offset={8}
                                        className="fill-foreground"
                                        fontSize={12}
                                    />
                                </Bar>
                            </BarChart>
                        </ChartContainer>
                        <ul className="sr-only">
                            {largest.map((payment) => (
                                <li key={payment.id}>
                                    {payment.name}:{' '}
                                    {formatMinorUnits(
                                        payment.target_minor,
                                        currency,
                                    )}
                                </li>
                            ))}
                        </ul>
                    </>
                ) : (
                    <p className="py-6 type-meta text-muted-foreground">
                        No yearly expenses in {currency}.
                    </p>
                )}
            </CardContent>
        </Card>
    );
}

export default function YearlyPayments({
    plan,
    recurring_plans,
    category_options,
    occurrences,
}: {
    plan: YearlyPaymentPlan;
    recurring_plans: YearlyPayment[];
    category_options: CategoryPickerOption[];
    occurrences: Occurrence[];
}) {
    const [open, setOpen] = useState(false);
    const [rateOpen, setRateOpen] = useState(false);
    const [editing, setEditing] = useState<YearlyPayment | null>(null);
    const query = new URLSearchParams(usePage().url.split('?')[1]);
    const planId = query.get('plan');
    const showBills = planId !== null || query.get('tab') === 'bills';
    const selectedPlan = recurring_plans.find(
        (payment) => String(payment.id) === planId,
    );
    const bills =
        planId === null
            ? occurrences
            : occurrences.filter((bill) => bill.plan_id === selectedPlan?.id);
    const combined = plan.combined_estimate;
    const planningRate = plan.planning_rate.pen_per_usd;
    const hasUsdCommitments = plan.native_targets.some(
        (target) =>
            target.currency === 'USD' &&
            BigInt(target.annual_target_minor) > 0n,
    );
    const active = recurring_plans.filter((payment) => payment.is_active);
    const paused = recurring_plans.filter((payment) => !payment.is_active);
    const edit = (payment: YearlyPayment) => {
        setEditing(payment);
        setOpen(true);
    };

    return (
        <>
            <Head title="Recurring expenses" />
            <main className="flex min-h-0 flex-1 flex-col gap-5 p-4 md:p-6">
                <div className="flex shrink-0 flex-wrap items-center justify-between gap-3">
                    <h1 className="type-page-title">Recurring expenses</h1>
                    <Button
                        onClick={() => {
                            setEditing(null);
                            setOpen(true);
                        }}
                    >
                        <Plus data-icon="inline-start" />
                        Add recurring expense
                    </Button>
                </div>
                <div className="grid min-h-0 flex-1 gap-4 xl:grid-cols-[minmax(0,1fr)_22rem] xl:grid-rows-[auto_minmax(0,1fr)]">
                    <aside className="contents min-h-0 min-w-0 flex-col gap-4 xl:col-start-2 xl:row-span-2 xl:flex xl:overflow-y-auto">
                        <Card className="order-1 shrink-0 gap-3 py-4 xl:order-none">
                            <CardHeader className="flex-row items-start justify-between gap-3">
                                <div>
                                    <CardTitle>Full-year target</CardTitle>
                                    <CardDescription>
                                        Yearly expenses, including cushions.
                                    </CardDescription>
                                </div>
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    aria-label="Edit planning rate"
                                    onClick={() => setRateOpen(true)}
                                >
                                    <SlidersHorizontal />
                                </Button>
                            </CardHeader>
                            <CardContent className="flex flex-col gap-4">
                                <div
                                    className="flex flex-col gap-2"
                                    data-test="yearly-payments-annual-target"
                                >
                                    <dl className="grid grid-cols-2 gap-4">
                                        {plan.native_targets.map((target) => (
                                            <div
                                                key={target.currency}
                                                className="min-w-0"
                                            >
                                                <dt className="type-meta text-muted-foreground">
                                                    {target.currency}
                                                </dt>
                                                <dd className="overflow-x-auto text-2xl font-semibold whitespace-nowrap tabular-nums">
                                                    {formatMinorUnits(
                                                        target.annual_target_minor,
                                                        target.currency,
                                                    )}
                                                </dd>
                                            </div>
                                        ))}
                                    </dl>
                                    {hasUsdCommitments && (
                                        <dl className="flex items-center justify-between gap-3 text-sm">
                                            <dt className="text-muted-foreground">
                                                Combined PEN estimate
                                            </dt>
                                            <dd className="min-w-0 overflow-x-auto font-medium whitespace-nowrap tabular-nums">
                                                {combined.annual_target_minor !==
                                                null ? (
                                                    formatMinorUnits(
                                                        combined.annual_target_minor,
                                                        'PEN',
                                                    )
                                                ) : (
                                                    <Button
                                                        variant="link"
                                                        size="sm"
                                                        onClick={() =>
                                                            setRateOpen(true)
                                                        }
                                                    >
                                                        Set planning rate
                                                    </Button>
                                                )}
                                            </dd>
                                        </dl>
                                    )}
                                </div>
                                <div
                                    className="flex flex-col gap-2 border-t pt-3"
                                    data-test="yearly-payments-monthly-plan"
                                >
                                    <h2 className="type-section-title">
                                        Monthly plan
                                    </h2>
                                    <dl className="grid grid-cols-2 gap-4">
                                        {plan.native_targets.map((target) => (
                                            <div
                                                key={target.currency}
                                                className="min-w-0"
                                            >
                                                <dt className="type-meta text-muted-foreground">
                                                    {target.currency}
                                                </dt>
                                                <dd className="overflow-x-auto font-semibold whitespace-nowrap tabular-nums">
                                                    {formatMinorUnits(
                                                        target.monthly_recommendation_minor,
                                                        target.currency,
                                                    )}
                                                </dd>
                                            </div>
                                        ))}
                                    </dl>
                                    {hasUsdCommitments &&
                                        combined.monthly_recommendation_minor !==
                                            null && (
                                            <dl className="flex items-center justify-between gap-3 text-sm">
                                                <dt className="text-muted-foreground">
                                                    Combined PEN estimate
                                                </dt>
                                                <dd className="min-w-0 overflow-x-auto font-medium whitespace-nowrap tabular-nums">
                                                    {formatMinorUnits(
                                                        combined.monthly_recommendation_minor,
                                                        'PEN',
                                                    )}
                                                </dd>
                                            </dl>
                                        )}
                                </div>
                                {(planningRate || !hasUsdCommitments) && (
                                    <button
                                        type="button"
                                        onClick={() => setRateOpen(true)}
                                        className="self-start type-meta text-muted-foreground underline-offset-4 hover:underline"
                                    >
                                        {planningRate
                                            ? `1 USD = S/ ${planningRate}`
                                            : 'Set an optional planning rate'}
                                    </button>
                                )}
                            </CardContent>
                        </Card>
                        <AnnualCosts
                            payments={active.filter(
                                (p) => p.frequency === 'yearly',
                            )}
                        />
                    </aside>
                    <Card
                        className={cn(
                            'min-h-0 min-w-0 gap-3 xl:order-none xl:col-start-1 xl:row-span-2 xl:row-start-1',
                            !showBills && 'order-2',
                        )}
                    >
                        <CardHeader>
                            <CardTitle>Commitments</CardTitle>
                        </CardHeader>
                        <CardContent className="flex min-h-0 flex-1 flex-col">
                            <Tabs
                                defaultValue={showBills ? 'bills' : 'active'}
                                className="flex min-h-0 flex-1 flex-col gap-3"
                            >
                                <TabsList className="shrink-0">
                                    <TabsTrigger value="bills">
                                        Bills{' '}
                                        <Badge variant="secondary">
                                            {
                                                bills.filter(
                                                    (b) => b.status !== 'paid',
                                                ).length
                                            }
                                        </Badge>
                                    </TabsTrigger>
                                    <TabsTrigger value="active">
                                        Active{' '}
                                        <Badge variant="secondary">
                                            {active.length}
                                        </Badge>
                                    </TabsTrigger>
                                    <TabsTrigger value="paused">
                                        Paused{' '}
                                        <Badge variant="secondary">
                                            {paused.length}
                                        </Badge>
                                    </TabsTrigger>
                                </TabsList>
                                <TabsContent
                                    value="bills"
                                    className="min-h-0 overflow-auto"
                                >
                                    {planId !== null && (
                                        <div
                                            className="sticky top-0 z-10 mb-2 flex items-center justify-between gap-2 border-b bg-card pb-2"
                                            data-test="bill-filter"
                                        >
                                            <span className="min-w-0 text-sm wrap-anywhere">
                                                {selectedPlan ? (
                                                    <>
                                                        Showing bills for{' '}
                                                        <strong>
                                                            {selectedPlan.name}
                                                        </strong>
                                                    </>
                                                ) : (
                                                    'This recurring expense is unavailable.'
                                                )}
                                            </span>
                                            <Button
                                                asChild
                                                variant="outline"
                                                size="sm"
                                                className="shrink-0"
                                            >
                                                <Link
                                                    href={index({
                                                        query: { tab: 'bills' },
                                                    })}
                                                    replace
                                                >
                                                    <X /> Clear filter
                                                </Link>
                                            </Button>
                                        </div>
                                    )}
                                    <Bills bills={bills} />
                                </TabsContent>
                                <TabsContent
                                    value="active"
                                    className="flex min-h-0 flex-col"
                                >
                                    <PaymentList
                                        payments={active}
                                        active
                                        onEdit={edit}
                                    />
                                </TabsContent>
                                <TabsContent
                                    value="paused"
                                    className="flex min-h-0 flex-col"
                                >
                                    <PaymentList
                                        payments={paused}
                                        active={false}
                                        onEdit={edit}
                                    />
                                </TabsContent>
                            </Tabs>
                        </CardContent>
                    </Card>
                </div>
            </main>
            <Dialog open={rateOpen} onOpenChange={setRateOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Planning exchange rate</DialogTitle>
                        <DialogDescription>
                            Convert USD targets into a combined PEN estimate.
                        </DialogDescription>
                    </DialogHeader>
                    <Form
                        {...saveRate.form()}
                        options={{ preserveScroll: true, preserveState: true }}
                        onSuccess={() => setRateOpen(false)}
                    >
                        {({ errors, processing }) => (
                            <FieldGroup>
                                <Field data-invalid={!!errors.pen_per_usd}>
                                    <FieldLabel htmlFor="planning-rate">
                                        PEN per USD
                                    </FieldLabel>
                                    <Input
                                        id="planning-rate"
                                        name="pen_per_usd"
                                        type="text"
                                        inputMode="decimal"
                                        defaultValue={
                                            plan.planning_rate.pen_per_usd ?? ''
                                        }
                                        placeholder="3.75"
                                        maxLength={255}
                                        aria-invalid={!!errors.pen_per_usd}
                                    />
                                    <p className="type-meta text-muted-foreground">
                                        Leave blank to clear.
                                    </p>
                                    <InputError message={errors.pen_per_usd} />
                                </Field>
                                <DialogFooter>
                                    <Button
                                        variant="outline"
                                        type="button"
                                        onClick={() => setRateOpen(false)}
                                    >
                                        Cancel
                                    </Button>
                                    <Button type="submit" disabled={processing}>
                                        {processing && (
                                            <Spinner data-icon="inline-start" />
                                        )}
                                        Save planning rate
                                    </Button>
                                </DialogFooter>
                            </FieldGroup>
                        )}
                    </Form>
                </DialogContent>
            </Dialog>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="max-h-[90dvh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>
                            {editing
                                ? 'Edit recurring expense'
                                : 'Add recurring expense'}
                        </DialogTitle>
                        <DialogDescription>
                            Planned bills reserve budget. Only recorded charges
                            count as spending.
                        </DialogDescription>
                    </DialogHeader>
                    <PaymentEditor
                        key={editing?.id ?? 'new'}
                        payment={editing}
                        categories={category_options}
                        onSaved={() => setOpen(false)}
                    />
                </DialogContent>
            </Dialog>
        </>
    );
}

YearlyPayments.layout = {
    breadcrumbs: [{ title: 'Recurring expenses', href: index() }],
    viewportConstrained: true,
};
