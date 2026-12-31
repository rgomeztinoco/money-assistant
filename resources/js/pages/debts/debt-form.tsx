import { useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { CategoryPicker } from '@/components/category-picker';
import type { CategoryPickerOption } from '@/components/category-picker';
import { Button } from '@/components/ui/button';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import {
    currencyUnitsToMinorUnits,
    minorUnitsToCurrencyUnits,
} from '@/lib/format-minor-units';
import { store, update } from '@/routes/debts';
import type { Debt } from './types';

export function DebtForm({
    debt,
    planId,
    today,
    onSaved,
}: {
    debt?: Debt;
    planId?: number;
    today: string;
    onSaved?: () => void;
}) {
    const {
        category_options,
        plan_options,
        purchase: source,
    } = usePage<{
        category_options: CategoryPickerOption[];
        plan_options: {
            id: number;
            name: string;
            currency: Debt['currency'];
            category_id: number | null;
            first_due_on: string;
        }[];
        purchase?: {
            id: number;
            description: string;
            currency: Debt['currency'];
            occurred_on: string;
            amount_minor: string;
        };
    }>().props;
    const purchase = debt ? null : source;
    const plan = plan_options.find((item) => item.id === planId);
    const form = useForm({
        purchase_id: purchase?.id ?? null,
        category_id: (plan?.category_id ?? debt?.category_id)?.toString() ?? '',
        repayment_mode:
            debt?.repayment_mode ?? (purchase ? 'financed' : 'spending'),
        plan_mode: purchase ? 'count' : plan ? 'link' : 'keep',
        plan_type: debt?.plan?.plan_type ?? 'obligation',
        payment_method:
            debt?.plan?.payment_method ?? (purchase ? 'card' : 'direct'),
        card_label: debt?.plan?.card_label ?? '',
        plan_id: plan?.id.toString() ?? '',
        installment_count: '',
        payment_minor: '',
        first_due_on: today,
        payoff_on: '',
        merchant: '',
        monthly_target_minor: debt?.plan
            ? ''
            : (debt?.monthly_target_minor ?? ''),
        name: debt?.name ?? purchase?.description ?? plan?.name ?? '',
        counterparty:
            debt?.counterparty ?? purchase?.description ?? plan?.name ?? '',
        direction: debt?.direction ?? 'owed',
        currency:
            debt?.currency ?? purchase?.currency ?? plan?.currency ?? 'PEN',
        opening_balance_minor: debt?.opening_balance_minor ?? '0',
        opened_on:
            debt?.opened_on ??
            purchase?.occurred_on ??
            plan?.first_due_on ??
            today,
    });
    const [opening, setOpening] = useState(
        debt
            ? minorUnitsToCurrencyUnits(debt.opening_balance_minor)
            : purchase
              ? minorUnitsToCurrencyUnits(purchase.amount_minor)
              : '',
    );
    const mode = form.data.plan_mode;
    const creatingPlan = ['count', 'fixed', 'date'].includes(mode);
    const [payment, setPayment] = useState('');
    const amount = currencyUnitsToMinorUnits(opening) ?? 0n;
    const remaining =
        amount -
        BigInt(debt?.opening_balance_minor ?? 0) +
        BigInt(debt?.balance_minor ?? 0);
    const count = BigInt(form.data.installment_count || '0');
    const field = (
        name: 'name' | 'counterparty' | 'opened_on',
        label: string,
        type = 'text',
    ) => (
        <Field data-invalid={Boolean(form.errors[name])}>
            <FieldLabel htmlFor={`debt-${name}`}>{label}</FieldLabel>
            <Input
                id={`debt-${name}`}
                type={type}
                value={form.data[name]}
                aria-invalid={Boolean(form.errors[name])}
                onChange={(event) => form.setData(name, event.target.value)}
                required
            />
            <FieldError>{form.errors[name]}</FieldError>
        </Field>
    );

    return (
        <form
            onSubmit={(event) => {
                event.preventDefault();
                const balance = currencyUnitsToMinorUnits(opening);

                if (balance === null || balance < 0n) {
                    form.setError(
                        'opening_balance_minor',
                        'Enter a balance of zero or more with up to two decimals.',
                    );

                    return;
                }

                form.transform((data) => ({
                    ...data,
                    opening_balance_minor: balance.toString(),
                    payment_minor:
                        mode === 'fixed'
                            ? currencyUnitsToMinorUnits(payment)?.toString()
                            : null,
                    installment_count:
                        mode === 'count' ? data.installment_count : null,
                    payoff_on: mode === 'date' ? data.payoff_on : null,
                    first_due_on: creatingPlan ? data.first_due_on : null,
                    plan_id: mode === 'link' ? data.plan_id : null,
                    payment_method:
                        data.direction === 'receivable' ||
                        (data.repayment_mode === 'spending' &&
                            data.payment_method === 'card')
                            ? 'direct'
                            : data.payment_method,
                }));

                if (debt) {
                    form.put(update.url(debt.id), {
                        preserveScroll: true,
                        onSuccess: onSaved,
                    });
                } else {
                    form.post(store.url(), { onSuccess: onSaved });
                }
            }}
        >
            <FieldGroup>
                {field('name', 'Debt name')}
                {field('counterparty', 'Person or institution')}
                <Field data-invalid={Boolean(form.errors.direction)}>
                    <FieldLabel htmlFor="debt-direction">
                        Who owes the money?
                    </FieldLabel>
                    <NativeSelect
                        id="debt-direction"
                        aria-invalid={Boolean(form.errors.direction)}
                        value={form.data.direction}
                        onChange={(event) =>
                            form.setData(
                                'direction',
                                event.target.value as Debt['direction'],
                            )
                        }
                        options={[
                            { value: 'owed', label: 'I owe' },
                            { value: 'receivable', label: 'Owed to me' },
                        ]}
                    />
                    <FieldError>{form.errors.direction}</FieldError>
                </Field>
                <Field data-invalid={Boolean(form.errors.currency)}>
                    <FieldLabel htmlFor="debt-currency">Currency</FieldLabel>
                    <NativeSelect
                        id="debt-currency"
                        aria-invalid={Boolean(form.errors.currency)}
                        value={form.data.currency}
                        onChange={(event) =>
                            form.setData(
                                'currency',
                                event.target.value as Debt['currency'],
                            )
                        }
                        options={[
                            { value: 'PEN', label: 'PEN' },
                            { value: 'USD', label: 'USD' },
                        ]}
                    />
                    <FieldError>{form.errors.currency}</FieldError>
                </Field>
                <Field
                    data-invalid={Boolean(form.errors.opening_balance_minor)}
                >
                    <FieldLabel htmlFor="debt-opening">
                        Opening balance
                    </FieldLabel>
                    <Input
                        id="debt-opening"
                        inputMode="decimal"
                        value={opening}
                        onChange={(event) => setOpening(event.target.value)}
                        aria-invalid={Boolean(
                            form.errors.opening_balance_minor,
                        )}
                        required
                    />
                    <FieldDescription>
                        Enter the amount still owed on the opening date.
                        Payments already included in this balance will not be
                        applied again.
                    </FieldDescription>
                    <FieldError>{form.errors.opening_balance_minor}</FieldError>
                </Field>
                {field('opened_on', 'Opening date', 'date')}
                {form.data.direction === 'owed' && (
                    <>
                        {!purchase && (
                            <Field>
                                <FieldLabel htmlFor="repayment-mode">
                                    Repayment reporting
                                </FieldLabel>
                                <NativeSelect
                                    id="repayment-mode"
                                    value={form.data.repayment_mode}
                                    onChange={(e) =>
                                        form.setData(
                                            'repayment_mode',
                                            e.target.value as
                                                'spending' | 'financed',
                                        )
                                    }
                                    options={[
                                        {
                                            value: 'spending',
                                            label: 'Count repayments as spending',
                                        },
                                        {
                                            value: 'financed',
                                            label: 'Purchase already recorded',
                                        },
                                    ]}
                                />
                            </Field>
                        )}
                        <Field>
                            <FieldLabel htmlFor="debt-category-trigger">
                                Payment category
                            </FieldLabel>
                            <CategoryPicker
                                id="debt-category"
                                name="category_id"
                                options={category_options}
                                value={form.data.category_id}
                                onValueChange={(value) =>
                                    form.setData('category_id', value)
                                }
                                allowEmpty
                            />
                            <FieldDescription>
                                Defaults to Debt payments. Each installment uses
                                this category.
                                {debt &&
                                    !debt.repayment_mode &&
                                    mode === 'link' &&
                                    form.data.repayment_mode === 'spending' &&
                                    ' Linking this plan will also count previous repayments in full under the selected category.'}
                            </FieldDescription>
                        </Field>
                    </>
                )}
                <Field>
                    <FieldLabel htmlFor="plan-mode">Recurring plan</FieldLabel>
                    <NativeSelect
                        id="plan-mode"
                        value={mode}
                        onChange={(e) =>
                            form.setData('plan_mode', e.target.value)
                        }
                        options={
                            debt?.plan
                                ? [
                                      { value: 'keep', label: debt.plan.name },
                                      {
                                          value: 'unlink',
                                          label: 'Unlink and keep recurring payment',
                                      },
                                  ]
                                : [
                                      ...(!purchase
                                          ? [
                                                {
                                                    value: 'keep',
                                                    label: 'No schedule',
                                                },
                                                {
                                                    value: 'link',
                                                    label: 'Link existing recurring payment',
                                                },
                                            ]
                                          : []),
                                      {
                                          value: 'count',
                                          label: 'Number of installments',
                                      },
                                      {
                                          value: 'date',
                                          label: 'Pay off by date',
                                      },
                                      {
                                          value: 'fixed',
                                          label: 'Fixed monthly amount',
                                      },
                                  ]
                        }
                    />
                </Field>
                {mode === 'link' && (
                    <Field>
                        <FieldLabel htmlFor="debt-plan">
                            Existing recurring payment
                        </FieldLabel>
                        <NativeSelect
                            required
                            id="debt-plan"
                            value={form.data.plan_id}
                            options={[
                                { value: '', label: 'Choose a plan' },
                                ...plan_options
                                    .filter(
                                        (p) =>
                                            p.currency === form.data.currency,
                                    )
                                    .map((p) => ({
                                        value: String(p.id),
                                        label: p.name + ' · ' + p.first_due_on,
                                    })),
                            ]}
                            onChange={(e) => {
                                const choice = plan_options.find(
                                    (p) => String(p.id) === e.target.value,
                                );
                                form.setData({
                                    ...form.data,
                                    plan_id: e.target.value,
                                    category_id:
                                        choice?.category_id?.toString() ??
                                        form.data.category_id,
                                });
                            }}
                        />
                    </Field>
                )}
                {creatingPlan && (
                    <>
                        <Field>
                            <FieldLabel htmlFor="first-due">
                                First monthly payment
                            </FieldLabel>
                            <Input
                                required
                                id="first-due"
                                type="date"
                                min={form.data.opened_on}
                                value={form.data.first_due_on}
                                onChange={(e) =>
                                    form.setData('first_due_on', e.target.value)
                                }
                            />
                        </Field>
                        {mode === 'count' && (
                            <Field>
                                <FieldLabel htmlFor="installments">
                                    Installments
                                </FieldLabel>
                                <Input
                                    id="installments"
                                    type="number"
                                    min="1"
                                    max="1200"
                                    required
                                    value={form.data.installment_count}
                                    onChange={(e) =>
                                        form.setData(
                                            'installment_count',
                                            e.target.value.replace(
                                                /[^0-9]/g,
                                                '',
                                            ),
                                        )
                                    }
                                />
                                {count > 0n && remaining > 0n && (
                                    <FieldDescription>
                                        {minorUnitsToCurrencyUnits(
                                            (remaining / count).toString(),
                                        )}{' '}
                                        {form.data.currency} monthly. The last
                                        payment includes any remainder.
                                    </FieldDescription>
                                )}
                            </Field>
                        )}
                        {mode === 'date' && (
                            <Field>
                                <FieldLabel htmlFor="payoff">
                                    Pay off by
                                </FieldLabel>
                                <Input
                                    required
                                    id="payoff"
                                    type="date"
                                    min={form.data.first_due_on}
                                    value={form.data.payoff_on}
                                    onChange={(e) =>
                                        form.setData(
                                            'payoff_on',
                                            e.target.value,
                                        )
                                    }
                                />
                            </Field>
                        )}
                        {mode === 'fixed' && (
                            <Field>
                                <FieldLabel htmlFor="debt-payment">
                                    Monthly payment
                                </FieldLabel>
                                <Input
                                    required
                                    inputMode="decimal"
                                    id="debt-payment"
                                    value={payment}
                                    onChange={(e) => setPayment(e.target.value)}
                                />
                            </Field>
                        )}
                        <Field>
                            <FieldLabel htmlFor="debt-merchant">
                                Match transaction description
                            </FieldLabel>
                            <Input
                                id="debt-merchant"
                                placeholder={form.data.counterparty}
                                value={form.data.merchant}
                                onChange={(e) =>
                                    form.setData('merchant', e.target.value)
                                }
                            />
                        </Field>
                    </>
                )}
                {(creatingPlan ||
                    mode === 'link' ||
                    (debt?.plan && mode === 'keep')) && (
                    <>
                        <Field>
                            <FieldLabel htmlFor="debt-type">
                                Commitment
                            </FieldLabel>
                            <NativeSelect
                                id="debt-type"
                                value={form.data.plan_type}
                                options={[
                                    {
                                        value: 'obligation',
                                        label: 'Obligation · carry unpaid bills forward',
                                    },
                                    {
                                        value: 'goal',
                                        label: 'Personal goal · flag missed months',
                                    },
                                ]}
                                onChange={(e) =>
                                    form.setData('plan_type', e.target.value)
                                }
                            />
                        </Field>
                        {form.data.direction === 'owed' && (
                            <Field>
                                <FieldLabel htmlFor="debt-method">
                                    Payment method
                                </FieldLabel>
                                <NativeSelect
                                    id="debt-method"
                                    value={form.data.payment_method}
                                    onChange={(e) =>
                                        form.setData(
                                            'payment_method',
                                            e.target.value,
                                        )
                                    }
                                    options={[
                                        {
                                            value: 'direct',
                                            label: 'Direct transaction',
                                        },
                                        {
                                            value: 'manual',
                                            label: 'Manual confirmation',
                                        },
                                        ...(form.data.repayment_mode ===
                                        'financed'
                                            ? [
                                                  {
                                                      value: 'card',
                                                      label: 'Part of a credit card payment',
                                                  },
                                              ]
                                            : []),
                                    ]}
                                />
                            </Field>
                        )}
                        {form.data.payment_method === 'card' && (
                            <Field>
                                <FieldLabel htmlFor="debt-card">
                                    Card label (optional)
                                </FieldLabel>
                                <Input
                                    id="debt-card"
                                    value={form.data.card_label}
                                    onChange={(e) =>
                                        form.setData(
                                            'card_label',
                                            e.target.value,
                                        )
                                    }
                                />
                            </Field>
                        )}
                    </>
                )}
                {Object.entries(form.errors)
                    .filter(
                        ([key]) =>
                            ![
                                'name',
                                'opening_balance_minor',
                                'currency',
                                'direction',
                                'counterparty',
                                'opened_on',
                            ].includes(key),
                    )
                    .map(([key, message]) => (
                        <FieldError key={key}>{message}</FieldError>
                    ))}
                <Button type="submit" disabled={form.processing}>
                    {debt ? 'Save debt' : 'Create debt'}
                </Button>
            </FieldGroup>
        </form>
    );
}
