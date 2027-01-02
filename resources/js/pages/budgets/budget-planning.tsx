import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Treemap } from 'recharts';
import { ChartContainer } from '@/components/ui/chart';
import { NativeSelect } from '@/components/ui/native-select';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { formatMinorUnits } from '@/lib/format-minor-units';
import { classify } from '@/routes/budgets';
import type { Currency } from '@/types';
import { Commitments } from './commitments';
import { PlanningList } from './planning-list';
import type { Budget, BudgetAmounts } from './index';

const groupColors = {
    needs: 'var(--chart-2)',
    wants: 'var(--chart-1)',
    savings: 'var(--chart-4)',
    unclassified: 'var(--muted-foreground)',
};
export type BudgetGroup = keyof typeof groupColors;
export type GroupOption = { value: BudgetGroup; label: string };
export type Classification = {
    id: number;
    path: string;
    parent_id: number | null;
    override: BudgetGroup | null;
    group: BudgetGroup;
};

function allocations(budgets: Budget[], selected?: Budget) {
    const rows = selected
        ? budgets.filter(
              (row) =>
                  row.id === selected.id ||
                  row.category.parent_budget_id === selected.id,
          )
        : budgets;
    const totals = new Map<number, bigint>();
    function allocate(id: number, amount: bigint) {
        totals.set(id, (totals.get(id) ?? 0n) + amount);
    }
    let scaled = false;

    for (const row of rows) {
        const parent = rows.find(
            (other) => other.id === row.category.parent_budget_id,
        );
        const children = rows.filter(
            (other) => other.category.parent_budget_id === row.id,
        );

        for (const [month, entry] of Object.entries(row.monthly)) {
            if (
                parent?.monthly[month] ||
                (selected && !selected.monthly[month])
            ) {
                continue;
            }

            const limit = BigInt(entry.period_minor);
            const parts = children.map((child) => ({
                id: child.id,
                amount: BigInt(child.monthly[month]?.period_minor ?? 0),
            }));
            const sum = parts.reduce((total, part) => total + part.amount, 0n);
            scaled ||= sum > limit;
            let assigned = 0n;
            let running = 0n;

            for (const part of parts) {
                running += part.amount;
                const next = sum > limit ? (running * limit) / sum : running;
                allocate(part.id, next - assigned);
                assigned = next;
            }

            allocate(row.id, limit - assigned);
        }
    }

    const tiles = rows
        .map((row) => {
            const amount = totals.get(row.id) ?? 0n;

            return {
                name: row.category.name,
                path: row.category.path,
                group: row.category.group,
                amount,
                size: Number(amount),
            };
        })
        .filter((tile) => tile.amount > 0n)
        .sort((a, b) => b.size - a.size);

    return { tiles, scaled };
}

export function BudgetPlanning({
    amounts,
    budgets,
    selectedId,
    options,
    classifications,
    currency,
}: {
    amounts: BudgetAmounts;
    budgets: Budget[];
    selectedId?: number;
    options: GroupOption[];
    classifications: Classification[];
    currency: Currency;
}) {
    const [saving, setSaving] = useState(false);
    const other =
        BigInt(amounts.actual_minor) - BigInt(amounts.recurring_paid_minor);
    const selected = budgets.find((row) => row.category.id === selectedId);
    const groups = Object.fromEntries(
        options.map(({ value, label }) => [
            value,
            { label, color: groupColors[value] },
        ]),
    );
    const displayed =
        selectedId !== undefined
            ? classifications.filter(
                  (c) => c.id === selectedId || c.parent_id === selectedId,
              )
            : classifications;
    const displayedIds = new Set(displayed.map((category) => category.id));
    const { tiles, scaled } = allocations(
        selectedId !== undefined && !selected
            ? budgets.filter((row) => displayedIds.has(row.category.id))
            : budgets,
        selected,
    );
    const ids = new Set(budgets.map((row) => row.category.id));
    const ordered = displayed.toSorted(
        (a, b) => Number(ids.has(b.id)) - Number(ids.has(a.id)),
    );

    return (
        <Tabs
            data-horizontal=""
            defaultValue={
                amounts.commitments.length ? 'payments' : 'allocation'
            }
            className="min-h-0 min-w-0 flex-1 gap-3"
            data-test="budget-planning"
        >
            {amounts.coverage_percent != null && (
                <p className="type-subtitle">
                    <strong className="text-foreground">
                        Budget coverage · {amounts.coverage_percent}%
                    </strong>{' '}
                    of purchases before refunds, including uncategorized
                    spending.
                </p>
            )}
            <TabsList
                variant="line"
                className="w-full shrink-0"
                aria-label="Planning views"
            >
                <TabsTrigger value="payments">Payments</TabsTrigger>
                <TabsTrigger value="allocation">Allocation</TabsTrigger>
                <TabsTrigger value="groups">Groups</TabsTrigger>
            </TabsList>
            <TabsContent value="payments" className="min-h-0 overflow-y-auto">
                {amounts.commitments.length ? (
                    <div className="grid min-w-0 gap-3">
                        <dl className="grid grid-cols-3 gap-2 rounded-lg bg-muted/60 p-3 text-sm tabular-nums">
                            <div>
                                <dt className="type-meta">Expected</dt>
                                <dd className="font-semibold wrap-anywhere">
                                    {formatMinorUnits(
                                        amounts.expected_minor,
                                        currency,
                                    )}
                                </dd>
                            </div>
                            <div>
                                <dt className="type-meta">Paid</dt>
                                <dd className="font-semibold wrap-anywhere">
                                    {formatMinorUnits(
                                        amounts.matched_minor,
                                        currency,
                                    )}
                                </dd>
                            </div>
                            <div>
                                <dt className="type-meta">Reserved</dt>
                                <dd className="font-semibold wrap-anywhere">
                                    {formatMinorUnits(
                                        amounts.planned_minor,
                                        currency,
                                    )}
                                </dd>
                            </div>
                            {other !== 0n && (
                                <div className="col-span-3 flex flex-wrap justify-between gap-1 border-t pt-2">
                                    <dt>Other spending</dt>
                                    <dd className="font-medium">
                                        {formatMinorUnits(
                                            String(other),
                                            currency,
                                        )}
                                    </dd>
                                </div>
                            )}
                        </dl>
                        <Commitments
                            key={selectedId ?? 'all'}
                            items={amounts.commitments}
                            currency={currency}
                        />
                    </div>
                ) : (
                    <p className="type-subtitle">
                        No recurring payments for this period.
                    </p>
                )}
            </TabsContent>
            <TabsContent
                value="allocation"
                className="min-h-0 min-w-0 overflow-y-auto"
            >
                {tiles.length > 0 ? (
                    <section
                        className="grid min-w-0 gap-3"
                        aria-label="Budget allocation"
                    >
                        <ChartContainer
                            config={groups}
                            className="aspect-auto h-52 w-full min-w-0"
                            data-test="allocation-treemap"
                        >
                            <Treemap
                                data={tiles}
                                dataKey="size"
                                nameKey="name"
                                isAnimationActive={false}
                                content={({
                                    depth,
                                    index,
                                    x,
                                    y,
                                    width,
                                    height,
                                }) => {
                                    const tile = tiles[index];

                                    if (depth === 0 || !tile) {
                                        return <g />;
                                    }

                                    const color = groups[tile.group].color;
                                    const amount = formatMinorUnits(
                                        tile.amount.toString(),
                                        currency,
                                    );
                                    const maxChars = Math.max(
                                        1,
                                        Math.floor((width - 16) / 7),
                                    );

                                    return (
                                        <g>
                                            <title>
                                                {tile.path} · {amount} ·{' '}
                                                {groups[tile.group].label}
                                            </title>
                                            <rect
                                                x={x + 1}
                                                y={y + 1}
                                                width={Math.max(0, width - 2)}
                                                height={Math.max(0, height - 2)}
                                                rx={4}
                                                fill={color}
                                                fillOpacity={0.28}
                                                stroke={color}
                                                strokeOpacity={0.45}
                                            />
                                            {height >= 26 && width >= 44 && (
                                                <text
                                                    x={x + 8}
                                                    y={y + 18}
                                                    fill="var(--foreground)"
                                                    fontWeight={600}
                                                >
                                                    {tile.name.length > maxChars
                                                        ? tile.name.slice(
                                                              0,
                                                              maxChars - 1,
                                                          ) + '…'
                                                        : tile.name}
                                                </text>
                                            )}
                                            {height >= 44 &&
                                                width >
                                                    amount.length * 7 + 12 && (
                                                    <text
                                                        x={x + 8}
                                                        y={y + 35}
                                                        fill="var(--foreground)"
                                                    >
                                                        {amount}
                                                    </text>
                                                )}
                                        </g>
                                    );
                                }}
                            />
                        </ChartContainer>
                        <dl className="grid grid-cols-2 gap-x-4 gap-y-2 type-row tabular-nums">
                            {options.map(({ value: group }) => {
                                const amount = tiles.reduce(
                                    (total, item) =>
                                        item.group === group
                                            ? total + item.amount
                                            : total,
                                    0n,
                                );

                                return (
                                    <div key={group} className="min-w-0">
                                        <dt className="flex items-center gap-1.5 type-meta">
                                            <span
                                                className="size-2.5 rounded-sm"
                                                style={{
                                                    backgroundColor:
                                                        groups[group].color,
                                                }}
                                            />
                                            {groups[group].label}
                                        </dt>
                                        <dd className="font-medium wrap-anywhere">
                                            {formatMinorUnits(
                                                amount.toString(),
                                                currency,
                                            )}
                                        </dd>
                                    </div>
                                );
                            })}
                        </dl>
                        {scaled && (
                            <p className="type-meta">
                                Child limits exceed a parent limit. The map
                                scales their shares to fit the parent.
                            </p>
                        )}
                    </section>
                ) : (
                    <p className="type-subtitle">
                        Add a limit to see your budget allocation.
                    </p>
                )}
            </TabsContent>
            <TabsContent value="groups" className="min-h-0 overflow-y-auto">
                <section className="grid min-w-0 gap-2">
                    <h3 className="type-section-title">Category groups</h3>
                    <p className="type-meta">
                        Applies across periods and currencies. Children inherit
                        their parent’s group by default.
                    </p>
                    <PlanningList
                        key={selectedId ?? 'all'}
                        items={ordered}
                        label="categories"
                        searchText={(category) => category.path}
                    >
                        {(page) =>
                            page.map((category) => (
                                <label
                                    key={category.id}
                                    className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-2 type-row"
                                >
                                    <span className="wrap-anywhere">
                                        {category.path}
                                    </span>
                                    <NativeSelect
                                        className="h-8 w-32 px-1 text-xs sm:w-40"
                                        disabled={saving}
                                        aria-label={
                                            'Group for ' + category.path
                                        }
                                        value={
                                            category.override ??
                                            (category.parent_id === null
                                                ? category.group
                                                : '')
                                        }
                                        options={
                                            category.parent_id === null
                                                ? options
                                                : [
                                                      {
                                                          value: '',
                                                          label:
                                                              'Inherit · ' +
                                                              groups[
                                                                  classifications.find(
                                                                      (c) =>
                                                                          c.id ===
                                                                          category.parent_id,
                                                                  )?.group ??
                                                                      category.group
                                                              ].label,
                                                      },
                                                      ...options,
                                                  ]
                                        }
                                        onChange={(e) => {
                                            setSaving(true);
                                            router.put(
                                                classify.url(category.id),
                                                {
                                                    group:
                                                        e.target.value || null,
                                                },
                                                {
                                                    preserveScroll: true,
                                                    preserveState: true,
                                                    onFinish: () =>
                                                        setSaving(false),
                                                },
                                            );
                                        }}
                                    />
                                </label>
                            ))
                        }
                    </PlanningList>
                </section>
            </TabsContent>
        </Tabs>
    );
}
