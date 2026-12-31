import type { Currency } from '@/types';

export type YearlyPayment = {
    ends_on?: string | null;
    occurrence_count?: number | null;
    debt_id?: number | null;
    incoming?: boolean;
    adjustment_pending?: boolean;
    id: number;
    frequency: 'weekly' | 'monthly' | 'yearly';
    category_id: number | null;
    merchant: string | null;
    first_due_on: string | null;
    name: string;
    amount_minor: string;
    currency: Currency;
    cushion_minor: string;
    target_minor: string;
    due_month_day: string | null;
    next_due_on: string | null;
    is_active: boolean;
};

export type YearlyPaymentTarget = {
    currency: Currency;
    annual_target_minor: string;
    monthly_recommendation_minor: string;
};

export type YearlyPaymentPlan = {
    upcoming_commitments: Pick<
        YearlyPayment,
        'id' | 'name' | 'next_due_on' | 'target_minor' | 'currency'
    >[];
    native_targets: YearlyPaymentTarget[];
    combined_estimate: {
        status: 'available' | 'unavailable';
        currency: Currency;
        annual_target_minor: string | null;
        monthly_recommendation_minor: string | null;
        unavailable_reason: string | null;
    };
    planning_rate: {
        pen_per_usd: string | null;
        direction: string;
        source: string;
    };

    calculation_date: string;
    timezone: string;
    assumptions: {
        target_scope: string;
        monthly_rounding: string;
        conversion_rounding: string;
        due_dates: string;
        planning_only: string;
    };
};

export type Occurrence = {
    plan_id: number;
    name: string;
    currency: Currency;
    amount_minor: string;
    scheduled_on: string;
    due_on: string;
    status: 'paid' | 'overdue' | 'planned' | 'missed' | 'partial';
    debt_id?: number;
    installment?: number;
    count?: number;
    outstanding_minor?: string;
    incoming?: boolean;
    payment_method?: string;
    payments?: { entry_id: number; date: string; amount_minor: string }[];
    paid_on: string | null;
    paid_minor: string | null;
    candidates: {
        id: number;
        date: string;
        description: string;
        amount_minor: string;
    }[];
};
