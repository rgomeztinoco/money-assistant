import { Form } from '@inertiajs/react';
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
import { minorUnitsToCurrencyUnits } from '@/lib/format-minor-units';
import { destroy, store, update } from '@/routes/budgets';
import type { Currency } from '@/types';
import type { Budget } from './index';

export function BudgetEditor({
    budget,
    categoryId,
    month,
    monthLabel,
    currency,
    options,
    onClose,
}: {
    budget: Budget | null;
    categoryId?: number;
    month: string;
    monthLabel: string;
    currency: Currency;
    options: CategoryPickerOption[];
    onClose: () => void;
}) {
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {budget ? 'Edit budget limit' : 'Add budget limit'}
                    </DialogTitle>
                    <DialogDescription>
                        {budget && `${budget.category.path} · `}
                        {monthLabel} · {currency}
                    </DialogDescription>
                </DialogHeader>
                <Form
                    {...(budget ? update.form(budget.id) : store.form())}
                    onSuccess={onClose}
                    options={{ preserveScroll: true }}
                >
                    {({ errors, processing }) => (
                        <>
                            <FieldGroup className="gap-4">
                                {budget === null && (
                                    <>
                                        <input
                                            type="hidden"
                                            name="month"
                                            value={month}
                                        />
                                        <input
                                            type="hidden"
                                            name="currency"
                                            value={currency}
                                        />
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
                                        id="budget-amount"
                                        name="amount"
                                        inputMode="decimal"
                                        defaultValue={
                                            budget
                                                ? minorUnitsToCurrencyUnits(
                                                      budget.limit_minor,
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
    monthLabel,
    currency,
    onClose,
}: {
    budget: Budget;
    monthLabel: string;
    currency: Currency;
    onClose: () => void;
}) {
    return (
        <AlertDialog open onOpenChange={(open) => !open && onClose()}>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>Remove budget limit?</AlertDialogTitle>
                    <AlertDialogDescription>
                        {budget.category.path} · {monthLabel} · {currency}
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <Form
                    {...destroy.form(budget.id)}
                    onSuccess={onClose}
                    options={{ preserveScroll: true }}
                >
                    {({ processing }) => (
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
                    )}
                </Form>
            </AlertDialogContent>
        </AlertDialog>
    );
}
