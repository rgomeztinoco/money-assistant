import { differenceInCalendarDays, parseISO } from 'date-fns';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogFooter,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { formatFullDate } from '@/lib/date-presentation';
import { formatMinorUnits } from '@/lib/format-minor-units';
import { matches } from '@/routes/yearly_payments';
import type { Occurrence } from '@/types/yearly-payment';
import { PlanningList } from '../budgets/planning-list';

type Charge = Occurrence['candidates'][number];

function ChargeList({
    bill,
    onChoose,
}: {
    bill: Occurrence;
    onChoose: (charge: Charge) => void;
}) {
    const [month, setMonth] = useState(bill.due_on.slice(0, 7));
    const [charges, setCharges] = useState<Charge[] | null>(null);
    const [error, setError] = useState(false);
    useEffect(() => {
        if (!month) {
            return;
        }

        const controller = new AbortController();
        fetch(
            matches.url(bill.plan_id, {
                query: { scheduled_on: bill.scheduled_on, month },
            }),
            {
                signal: controller.signal,
                headers: { Accept: 'application/json' },
            },
        )
            .then((response) => {
                if (!response.ok) {
                    throw new Error();
                }

                return response.json();
            })
            .then((data: Charge[]) => {
                if (!controller.signal.aborted) {
                    setCharges(data);
                }
            })
            .catch(() => {
                if (!controller.signal.aborted) {
                    setError(true);
                }
            });

        return () => controller.abort();
    }, [month, bill.plan_id, bill.scheduled_on]);

    return (
        <>
            <label className="grid gap-2 text-sm font-medium">
                Payment month
                <Input
                    type="month"
                    value={month}
                    onChange={(event) => {
                        setMonth(event.target.value);
                        setCharges(null);
                        setError(false);
                    }}
                />
            </label>
            {error ? (
                <p role="alert">
                    Couldn’t load transactions. Close and try again.
                </p>
            ) : !month ? null : !charges ? (
                <p>Loading transactions…</p>
            ) : !charges.length ? (
                <p className="type-subtitle">
                    No eligible transactions this month.
                </p>
            ) : (
                <PlanningList
                    items={charges}
                    label="transactions"
                    searchText={(item) =>
                        item.description +
                        ' ' +
                        item.date +
                        ' ' +
                        formatMinorUnits(item.amount_minor, bill.currency)
                    }
                >
                    {(page) => (
                        <ul className="divide-y">
                            {page.map((item) => (
                                <li key={item.id}>
                                    <Button
                                        className="h-auto w-full justify-between gap-3 py-3 text-left whitespace-normal"
                                        variant="ghost"
                                        onClick={() => onChoose(item)}
                                    >
                                        <span className="min-w-0 wrap-anywhere">
                                            {item.description}
                                            <span className="block type-meta">
                                                {formatFullDate(item.date)}
                                            </span>
                                        </span>
                                        <span className="shrink-0 tabular-nums">
                                            {formatMinorUnits(
                                                item.amount_minor,
                                                bill.currency,
                                            )}
                                        </span>
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}
                </PlanningList>
            )}
        </>
    );
}

export function MatchCharge({
    bill,
    initial,
    portion,
    processing,
    error,
    onClose,
    onConfirm,
}: {
    bill: Occurrence;
    initial: Charge | null;
    portion: bigint | null;
    processing: boolean;
    error?: string;
    onClose: () => void;
    onConfirm: (id: number) => void;
}) {
    const [charge, setCharge] = useState(initial);
    const money = (amount: string) => formatMinorUnits(amount, bill.currency);
    const expected = bill.outstanding_minor ?? bill.amount_minor;
    const isCard = bill.payment_method === 'card';
    const actual = isCard ? (portion ?? 0n) : BigInt(charge?.amount_minor ?? 0);
    const delta = actual - BigInt(expected);
    const days = charge
        ? differenceInCalendarDays(parseISO(charge.date), parseISO(bill.due_on))
        : 0;
    const invalid =
        isCard &&
        charge &&
        (actual <= 0n || actual > BigInt(charge.amount_minor));

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[90svh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>
                        {charge ? 'Review match' : 'Find a transaction'}
                    </DialogTitle>
                    <DialogDescription>
                        {bill.name} · Due {formatFullDate(bill.due_on)} ·{' '}
                        {money(expected)}
                    </DialogDescription>
                </DialogHeader>
                {charge ? (
                    <>
                        <div className="grid gap-3 rounded-lg bg-muted/60 p-4 text-sm tabular-nums">
                            <div className="flex justify-between gap-2">
                                <span>Expected</span>
                                <strong>{money(expected)}</strong>
                            </div>
                            <div className="flex justify-between gap-2">
                                <div className="min-w-0 wrap-anywhere">
                                    {charge.description}
                                    <p className="type-meta">
                                        {formatFullDate(charge.date)}
                                    </p>
                                </div>
                                <strong className="shrink-0">
                                    {money(charge.amount_minor)}
                                </strong>
                            </div>
                            {isCard && (
                                <div className="flex justify-between">
                                    <span>Card portion</span>
                                    <strong>{money(String(actual))}</strong>
                                </div>
                            )}
                            <div className="flex flex-wrap justify-between gap-2 border-t pt-3 font-medium">
                                <span>
                                    {days === 0
                                        ? 'On time'
                                        : Math.abs(days) +
                                          (Math.abs(days) === 1
                                              ? ' day '
                                              : ' days ') +
                                          (days > 0 ? 'late' : 'early')}
                                </span>
                                <span>
                                    {delta === 0n
                                        ? 'Exact amount'
                                        : money(
                                              String(
                                                  delta < 0n ? -delta : delta,
                                              ),
                                          ) + (delta > 0n ? ' extra' : ' less')}
                                </span>
                            </div>
                        </div>
                        {invalid && (
                            <p role="alert">
                                Enter a card portion within the available
                                amount.
                            </p>
                        )}
                        {error && (
                            <p
                                role="alert"
                                className="text-sm text-destructive"
                            >
                                {error}
                            </p>
                        )}
                        <DialogFooter>
                            <Button variant="outline" onClick={onClose}>
                                Cancel
                            </Button>
                            <Button
                                disabled={processing || Boolean(invalid)}
                                onClick={() => onConfirm(charge.id)}
                            >
                                Confirm match
                            </Button>
                        </DialogFooter>
                    </>
                ) : (
                    <ChargeList bill={bill} onChoose={setCharge} />
                )}
            </DialogContent>
        </Dialog>
    );
}
