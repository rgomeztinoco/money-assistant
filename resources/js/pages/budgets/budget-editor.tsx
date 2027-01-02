import { Form } from '@inertiajs/react';
import { format, parseISO } from 'date-fns';
import { useState } from 'react';
import { CategoryPicker } from '@/components/category-picker';
import type { CategoryPickerOption } from '@/components/category-picker';
import InputError from '@/components/input-error';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Field, FieldGroup, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import {
    currencyUnitsToMinorUnits,
    formatMinorUnits,
    minorUnitsToCurrencyUnits,
} from '@/lib/format-minor-units';
import { destroy, store, update } from '@/routes/budgets';
import type { Currency } from '@/types';
import { Commitments } from './commitments';
import type { EditorMonths } from './commitments';
import type { Budget } from './index';

function EffectiveMonth({
    months,
    month,
    onChange,
}: {
    months: string[];
    month: string;
    onChange: (month: string) => void;
}) {
    return (
        <Field>
            <FieldLabel htmlFor="budget-month">Effective from</FieldLabel>
            <NativeSelect
                id="budget-month"
                name="month"
                value={month}
                onChange={(event) => onChange(event.target.value)}
                options={months.map((value) => ({
                    value,
                    label: format(parseISO(value + '-01'), 'MMMM yyyy'),
                }))}
            />
        </Field>
    );
}

function initialMonth(budget: Budget | null, month: string) {
    return budget && !budget.monthly[month]
        ? Object.keys(budget.monthly)[0]
        : month;
}

export function BudgetEditor({
    budget,
    editorMonths,
    categoryId,
    month: defaultMonth,
    months,
    currency,
    options,
    onClose,
}: {
    budget: Budget | null;
    editorMonths: EditorMonths;
    categoryId?: number;
    month: string;
    months: string[];
    currency: Currency;
    options: CategoryPickerOption[];
    onClose: () => void;
}) {
    const [month, setMonth] = useState(
        categoryId ? defaultMonth : initialMonth(budget, defaultMonth),
    );
    const effective = budget?.monthly[month];
    const [category, setCategory] = useState(
        String(budget?.category.id ?? categoryId ?? ''),
    );
    const [draft, setDraft] = useState<string | null>(null);
    const report = editorMonths[Number(category)]?.[month];
    const items = report?.commitments ?? [];
    const spent = BigInt(report?.actual_minor ?? 0);
    const reserved = report?.closed
        ? 0n
        : items.reduce(
              (sum, item) =>
                  sum +
                  (item.status === 'paid' ? 0n : BigInt(item.amount_minor)),
              0n,
          );
    const committed = spent + reserved;
    const amount =
        draft ??
        (effective ? minorUnitsToCurrencyUnits(effective.limit_minor) : '');
    const limit = currencyUnitsToMinorUnits(amount);
    const left = limit === null ? null : limit - committed;
    const [available, setAvailable] = useState<string | null>(null);
    function reset() {
        setDraft(null);
        setAvailable(null);
    }
    const manual = effective && effective.id > 0;

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[90svh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>
                        {budget ? 'Edit budget limit' : 'Add budget limit'}
                    </DialogTitle>
                    <DialogDescription>
                        {budget && `${budget.category.path} · `}
                        {currency} · Applies until the next change.
                    </DialogDescription>
                </DialogHeader>
                <Form
                    {...(manual ? update.form(effective.id) : store.form())}
                    onSuccess={onClose}
                    options={{ preserveScroll: true }}
                >
                    {({ errors, processing }) => (
                        <>
                            <FieldGroup className="gap-4">
                                <EffectiveMonth
                                    months={
                                        budget?.category.archived
                                            ? Object.keys(budget.monthly)
                                            : months
                                    }
                                    month={month}
                                    onChange={(value) => {
                                        setMonth(value);
                                        reset();
                                    }}
                                />
                                <InputError message={errors.month} />
                                {budget && !manual && (
                                    <input
                                        type="hidden"
                                        name="category_id"
                                        value={budget.category.id}
                                    />
                                )}
                                <input
                                    type="hidden"
                                    name="currency"
                                    value={currency}
                                />
                                {budget === null && (
                                    <>
                                        <Field>
                                            <FieldLabel htmlFor="budget-category">
                                                Category
                                            </FieldLabel>
                                            <CategoryPicker
                                                id="budget-category"
                                                name="category_id"
                                                options={options}
                                                value={category}
                                                onValueChange={(value) => {
                                                    setCategory(value);
                                                    reset();
                                                }}
                                                allowEmpty={false}
                                                allowCreate={false}
                                                aria-invalid={
                                                    !!errors.category_id
                                                }
                                            />
                                            <InputError
                                                message={errors.category_id}
                                            />
                                        </Field>
                                    </>
                                )}
                                <Field>
                                    <FieldLabel htmlFor="budget-amount">
                                        Monthly limit ({currency})
                                    </FieldLabel>
                                    <Input
                                        key={month}
                                        id="budget-amount"
                                        name="amount"
                                        inputMode="decimal"
                                        value={amount}
                                        onChange={(e) => {
                                            setDraft(e.target.value);
                                            setAvailable(null);
                                        }}
                                        required
                                        aria-invalid={!!errors.amount}
                                    />
                                    <InputError message={errors.amount} />
                                </Field>
                                {category && (
                                    <>
                                        <Field>
                                            <FieldLabel htmlFor="budget-available">
                                                Available after payments (
                                                {currency})
                                            </FieldLabel>
                                            <Input
                                                inputMode="decimal"
                                                id="budget-available"
                                                value={
                                                    available ??
                                                    (left === null
                                                        ? ''
                                                        : minorUnitsToCurrencyUnits(
                                                              left.toString(),
                                                          ))
                                                }
                                                onChange={(e) => {
                                                    const value =
                                                        e.target.value;
                                                    setAvailable(value);
                                                    const desired =
                                                        currencyUnitsToMinorUnits(
                                                            value,
                                                        );
                                                    setDraft(
                                                        desired === null
                                                            ? ''
                                                            : minorUnitsToCurrencyUnits(
                                                                  (
                                                                      desired +
                                                                      committed
                                                                  ).toString(),
                                                              ),
                                                    );
                                                }}
                                            />
                                            <p className="type-meta text-muted-foreground">
                                                {formatMinorUnits(
                                                    spent.toString(),
                                                    currency,
                                                )}{' '}
                                                spent ·{' '}
                                                {formatMinorUnits(
                                                    reserved.toString(),
                                                    currency,
                                                )}{' '}
                                                reserved
                                            </p>
                                            {left !== null && left < 0n && (
                                                <p className="text-sm text-destructive">
                                                    {formatMinorUnits(
                                                        (-left).toString(),
                                                        currency,
                                                    )}{' '}
                                                    over limit
                                                </p>
                                            )}
                                        </Field>
                                        <Commitments
                                            key={category + month}
                                            items={items}
                                            currency={currency}
                                        />
                                    </>
                                )}
                            </FieldGroup>
                            <DialogFooter className="mt-4">
                                <DialogClose asChild>
                                    <Button type="button" variant="outline">
                                        Cancel
                                    </Button>
                                </DialogClose>
                                <Button type="submit" disabled={processing}>
                                    {budget ? 'Save limit' : 'Add limit'}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

export function RemoveBudgetDialog({
    budget,
    month: defaultMonth,
    months,
    currency,
    onClose,
}: {
    budget: Budget;
    month: string;
    months: string[];
    currency: Currency;
    onClose: (removed?: boolean) => void;
}) {
    const [month, setMonth] = useState(
        budget.monthly[defaultMonth]?.id > 0
            ? defaultMonth
            : months.find((value) => budget.monthly[value]?.id > 0)!,
    );

    return (
        <AlertDialog open onOpenChange={(open) => !open && onClose()}>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>Remove budget limit?</AlertDialogTitle>
                    <AlertDialogDescription>
                        {budget.category.path} · {currency}. Earlier months and
                        later scheduled changes are preserved.
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <Form
                    {...destroy.form(budget.monthly[month].id)}
                    onSuccess={() => onClose(true)}
                    options={{ preserveScroll: true }}
                >
                    {({ processing, errors }) => (
                        <>
                            <EffectiveMonth
                                months={months.filter(
                                    (value) => budget.monthly[value]?.id > 0,
                                )}
                                month={month}
                                onChange={setMonth}
                            />
                            <InputError message={errors.month} />
                            <AlertDialogFooter>
                                <AlertDialogCancel>Cancel</AlertDialogCancel>
                                <Button
                                    type="submit"
                                    variant="destructive"
                                    disabled={processing}
                                >
                                    Remove limit
                                </Button>
                            </AlertDialogFooter>
                        </>
                    )}
                </Form>
            </AlertDialogContent>
        </AlertDialog>
    );
}
