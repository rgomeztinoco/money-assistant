import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import update from '@/actions/App/Http/Controllers/RecurringOccurrenceController';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatContextualDate } from '@/lib/date-presentation';
import { formatMinorUnits } from '@/lib/format-minor-units';
import type { Occurrence } from '@/types/yearly-payment';

function Bill({ bill }: { bill: Occurrence }) {
    const [editing, setEditing] = useState(false);
    const form = useForm({
        scheduled_on: bill.scheduled_on,
        rescheduled_to: bill.due_on,
        action: '',
        transaction_id: null as number | null,
    });
    function save(action: string, id?: number) {
        form.transform((data) => ({
            ...data,
            action,
            transaction_id: id ?? null,
        }));
        form.put(update.url(bill.plan_id), {
            preserveScroll: true,
            onSuccess: () => setEditing(false),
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
                        {formatContextualDate(bill.paid_on ?? bill.due_on)}
                        {bill.paid_on && (
                            <> · Due {formatContextualDate(bill.due_on)}</>
                        )}
                    </div>
                </div>
                <p className="text-right font-medium tabular-nums">
                    {formatMinorUnits(
                        bill.paid_minor ?? bill.amount_minor,
                        bill.currency,
                    )}
                </p>
            </div>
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
                        disabled={form.processing}
                        onClick={() => save('match', charge.id)}
                    >
                        Match charge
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
                            disabled={form.processing}
                            onClick={() => save('reschedule')}
                        >
                            Save date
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
                            Reschedule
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
                    <Bill bill={b} key={b.plan_id + '-' + b.scheduled_on} />
                ))}
            </ul>
            {paid.length > 0 && (
                <>
                    <h3 className="mt-4 font-medium">Matched charges</h3>
                    <ul className="divide-y">
                        {paid.map((b) => (
                            <Bill
                                bill={b}
                                key={b.plan_id + '-' + b.scheduled_on}
                            />
                        ))}
                    </ul>
                </>
            )}
        </div>
    );
}
