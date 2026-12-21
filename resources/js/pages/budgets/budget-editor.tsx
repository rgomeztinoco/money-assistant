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
import { minorUnitsToCurrencyUnits } from '@/lib/format-minor-units';
import { destroy, store, update } from '@/routes/budgets';
import type { Currency } from '@/types';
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
    categoryId,
    month: defaultMonth,
    months,
    currency,
    options,
    onClose,
}: {
    budget: Budget | null;
    categoryId?: number;
    month: string;
    months: string[];
    currency: Currency;
    options: CategoryPickerOption[];
    onClose: () => void;
}) {
    const [month, setMonth] = useState(initialMonth(budget, defaultMonth));
    const effective = budget?.monthly[month];

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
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
                    {...(effective ? update.form(effective.id) : store.form())}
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
                                    onChange={setMonth}
                                />
                                <InputError message={errors.month} />
                                {budget && !effective && (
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
                                                defaultValue={categoryId?.toString()}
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
                                        defaultValue={
                                            effective
                                                ? minorUnitsToCurrencyUnits(
                                                      effective.limit_minor,
                                                  )
                                                : ''
                                        }
                                        required
                                        aria-invalid={!!errors.amount}
                                    />
                                    <InputError message={errors.amount} />
                                </Field>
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
    const [month, setMonth] = useState(initialMonth(budget, defaultMonth));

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
                                    (value) => budget.monthly[value],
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
