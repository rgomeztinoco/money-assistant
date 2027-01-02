import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import update from '@/actions/App/Http/Controllers/RecurringOccurrenceController';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatContextualDate } from '@/lib/date-presentation';
import {
    currencyUnitsToMinorUnits,
    minorUnitsToCurrencyUnits,
    formatMinorUnits,
} from '@/lib/format-minor-units';
import type { Occurrence } from '@/types/yearly-payment';

import { MatchCharge } from './match-charge';

function Bill({ bill }: { bill: Occurrence }) {
    const [charge, setCharge] = useState(
        minorUnitsToCurrencyUnits(bill.amount_minor),
    );
    const [paid, setPaid] = useState(
        minorUnitsToCurrencyUnits(bill.outstanding_minor ?? bill.amount_minor),
    );
    const [interest, setInterest] = useState('');
    const [cover, setCover] = useState(false);
    const [review, setReview] = useState<
        Occurrence['candidates'][number] | null | undefined
    >(undefined);
    const [editing, setEditing] = useState(false);
    const form = useForm({
        scheduled_on: bill.scheduled_on,
        rescheduled_to: bill.due_on,
        action: '',
        paid_on: '',
        transaction_id: null as number | null,
    });
    function save(action: string, id?: number) {
        const part = currencyUnitsToMinorUnits(interest);

        if (
            ['confirm', 'match'].includes(action) &&
            interest.trim() &&
            (part === null || part < 0n)
        ) {
            form.setError(
                'action',
                'Enter nonnegative interest with up to two decimal places.',
            );

            return;
        }

        form.transform((data) => ({
            ...data,
            action,
            manual: review === null,
            cover_next: cover,
            interest_minor: ['match', 'confirm'].includes(action)
                ? part?.toString()
                : null,
            amount_minor:
                action === 'reschedule'
                    ? currencyUnitsToMinorUnits(charge)?.toString()
                    : null,
            paid_minor:
                action === 'confirm' ||
                (action === 'match' && bill.payment_method === 'card')
                    ? currencyUnitsToMinorUnits(paid)?.toString()
                    : null,
            transaction_id: id ?? null,
        }));
        form.put(update.url(bill.plan_id), {
            preserveScroll: true,
            onSuccess: () => {
                setEditing(false);
                setReview(undefined);
            },
        });
    }

    return (
        <li className="grid gap-2 py-3">
            <div className="flex items-center justify-between gap-3">
                <div className="min-w-0">
                    <p className="truncate font-medium">{bill.name}</p>
                    <div className="flex flex-wrap items-center gap-2 type-meta text-muted-foreground">
                        <Badge
                            variant={
                                bill.status === 'overdue'
                                    ? 'destructive'
                                    : 'secondary'
                            }
                            className="capitalize"
                        >
                            {bill.status}
                        </Badge>
                        {bill.incoming && 'Collection · '}
                        {bill.installment &&
                            bill.count &&
                            bill.installment + ' of ' + bill.count + ' · '}
                        {formatContextualDate(bill.paid_on ?? bill.due_on)}
                        {bill.paid_on && (
                            <> · Due {formatContextualDate(bill.due_on)}</>
                        )}
                    </div>
                </div>
                <div className="text-right font-medium tabular-nums">
                    {formatMinorUnits(
                        bill.paid_minor ?? bill.amount_minor,
                        bill.currency,
                    )}
                    {bill.status === 'paid' &&
                        bill.paid_minor !== null &&
                        bill.paid_minor !== bill.amount_minor && (
                            <p className="type-meta">
                                Expected{' '}
                                {formatMinorUnits(
                                    bill.amount_minor,
                                    bill.currency,
                                )}
                            </p>
                        )}
                </div>
            </div>
            {bill.debt_id &&
                bill.status !== 'paid' &&
                bill.status !== 'missed' && (
                    <div className="grid gap-2">
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="type-meta">
                                {formatMinorUnits(
                                    bill.outstanding_minor ?? bill.amount_minor,
                                    bill.currency,
                                )}{' '}
                                still due
                            </span>
                            <Input
                                className="w-28"
                                aria-label="Amount paid"
                                value={paid}
                                inputMode="decimal"
                                onChange={(e) => setPaid(e.target.value)}
                            />
                            <Input
                                aria-label="Interest included"
                                placeholder="Interest (optional)"
                                className="w-36"
                                value={interest}
                                inputMode="decimal"
                                onChange={(e) => setInterest(e.target.value)}
                            />
                            <Input
                                aria-label="Payment date"
                                type="date"
                                className="w-auto"
                                value={form.data.paid_on}
                                onChange={(e) =>
                                    form.setData('paid_on', e.target.value)
                                }
                            />
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={
                                    form.processing ||
                                    (currencyUnitsToMinorUnits(paid) ?? 0n) <=
                                        0n
                                }
                                onClick={() => save('confirm')}
                            >
                                Confirm without transaction
                            </Button>
                        </div>
                        <label className="flex gap-2 type-meta">
                            <input
                                type="checkbox"
                                checked={cover}
                                onChange={(e) => setCover(e.target.checked)}
                            />
                            Apply excess to following installments
                        </label>
                        {bill.payments?.length ? (
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => save('undo')}
                            >
                                Undo last match
                            </Button>
                        ) : null}
                    </div>
                )}
            {bill.candidates.map((charge) => (
                <div
                    className="flex flex-wrap items-center justify-between gap-2 rounded-md bg-muted p-2 text-sm"
                    key={charge.id}
                >
                    <span className="break-all">
                        {charge.description} ·{' '}
                        {formatContextualDate(charge.date)} ·{' '}
                        {formatMinorUnits(charge.amount_minor, bill.currency)}
                    </span>
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={
                            form.processing ||
                            (bill.payment_method === 'card' &&
                                (currencyUnitsToMinorUnits(paid) ?? 0n) <= 0n)
                        }
                        onClick={() => setReview(charge)}
                    >
                        {bill.payment_method === 'card'
                            ? 'Confirm card portion'
                            : 'Match charge'}
                    </Button>
                </div>
            ))}
            <div className="flex flex-wrap items-center gap-2">
                {bill.status === 'paid' ? (
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={form.processing}
                        onClick={() => save('undo')}
                    >
                        Undo match
                    </Button>
                ) : editing ? (
                    <>
                        <Input
                            aria-label="Installment amount"
                            className="w-28"
                            value={charge}
                            inputMode="decimal"
                            onChange={(e) => setCharge(e.target.value)}
                        />
                        <Input
                            aria-label="New due date"
                            type="date"
                            className="w-auto"
                            value={form.data.rescheduled_to}
                            onChange={(e) =>
                                form.setData('rescheduled_to', e.target.value)
                            }
                        />
                        <Button
                            size="sm"
                            disabled={
                                form.processing ||
                                (currencyUnitsToMinorUnits(charge) ?? 0n) <= 0n
                            }
                            onClick={() => save('reschedule')}
                        >
                            Save changes
                        </Button>
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={() => setEditing(false)}
                        >
                            Cancel
                        </Button>
                    </>
                ) : (
                    <>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => setEditing(true)}
                        >
                            Edit date or amount
                        </Button>
                        <Button
                            size="sm"
                            variant="ghost"
                            disabled={form.processing}
                            onClick={() => save('skip')}
                        >
                            Skip once
                        </Button>
                    </>
                )}
            </div>
            {!['paid', 'missed'].includes(bill.status) &&
                bill.payment_method !== 'manual' &&
                !editing && (
                    <Button
                        size="sm"
                        variant="link"
                        className="justify-self-start px-0"
                        onClick={() => {
                            form.clearErrors();
                            setReview(null);
                        }}
                    >
                        Find a transaction
                    </Button>
                )}
            {review !== undefined && (
                <MatchCharge
                    bill={bill}
                    initial={review}
                    portion={currencyUnitsToMinorUnits(paid)}
                    processing={form.processing}
                    error={Object.values(form.errors)[0]}
                    onClose={() => setReview(undefined)}
                    onConfirm={(id) => save('match', id)}
                />
            )}
            <InputError message={Object.values(form.errors)[0]} />
        </li>
    );
}

export function Bills({ bills }: { bills: Occurrence[] }) {
    const pending = bills.filter((b) => b.status !== 'paid');
    const paid = bills.filter((b) => b.status === 'paid').reverse();

    return (
        <div className="pr-2 text-sm">
            <p className="type-meta text-muted-foreground">
                Overdue and due in the next 90 days
            </p>
            {!pending.length && <p className="py-4">No bills due.</p>}
            <ul className="divide-y">
                {pending.map((b) => (
                    <Bill
                        bill={b}
                        key={
                            b.plan_id +
                            '-' +
                            b.scheduled_on +
                            '-' +
                            b.paid_minor +
                            '-' +
                            b.amount_minor
                        }
                    />
                ))}
            </ul>
            {paid.length > 0 && (
                <>
                    <h3 className="mt-4 font-medium">Matched charges</h3>
                    <ul className="divide-y">
                        {paid.map((b) => (
                            <Bill
                                bill={b}
                                key={
                                    b.plan_id +
                                    '-' +
                                    b.scheduled_on +
                                    '-' +
                                    b.paid_minor +
                                    '-' +
                                    b.amount_minor
                                }
                            />
                        ))}
                    </ul>
                </>
            )}
        </div>
    );
}
