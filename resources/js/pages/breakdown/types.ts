import type { RecordedCoverageSource } from '@/components/source-coverage';
import type {
    Currency,
    IncomeSource,
    MoneyMovementDetails,
    ReportingPeriod,
} from '@/types';

export type BreakdownPeriod = ReportingPeriod;

export type CurrencyAmounts = Record<Currency, string>;

export type BreakdownCategory = {
    id: number | null;
    name: string;
};

export type BreakdownCategoryOption = {
    id: number;
    name: string;
    path: string;
    parent: { id: number; name: string } | null;
};

export type BreakdownCategoryGroup = {
    category: BreakdownCategory;
    amount_minor: CurrencyAmounts;
    percentage: CurrencyAmounts;
    direct_amount_minor: CurrencyAmounts;
    direct_percentage: CurrencyAmounts;
    children: Array<{
        category: { id: number; name: string };
        amount_minor: CurrencyAmounts;
        percentage: CurrencyAmounts;
    }>;
};

export type BreakdownDay = {
    date: string;
    date_to: string;
    net_spending_minor: CurrencyAmounts;
    transaction_count: number;
};

type BreakdownTransactionBase = {
    category_amounts_minor: Record<string, string>;
    net_spending_minor: string;
    income_minor: string;
    id: number;
    debt_allocation: {
        debt_id: number;
        debt_name: string;
        principal_minor: string;
        interest_minor: string;
        kind: 'funding' | 'repayment';
    } | null;
    occurred_on: string;
    amount_minor: string;
    currency: Currency;
    description: string;
    category: { id: number; name: string; parent_id: number | null } | null;
    original_spending_id: number | null;
    merchant_match_count: number;
    instrument_label: string | null;
    instrument_last_four: string | null;
    confirmed_at: string;
    statement_import_id: number | null;
    split: Array<{
        id: string;
        amount_minor: string;
        category: { id: number; name: string; parent_id: number | null } | null;
    }> | null;
};

export type BreakdownTransaction = BreakdownTransactionBase &
    MoneyMovementDetails;

export type BreakdownTransactionDay = {
    date: string;
    net_spending_minor: CurrencyAmounts;
    income_minor: CurrencyAmounts;
    moved_to_savings_minor: CurrencyAmounts;
    transactions: BreakdownTransaction[];
};

export type BreakdownProps = {
    currency_filter: Currency | null;
    period: BreakdownPeriod;
    coverage: {
        date_from: string | null;
        date_to: string | null;
        transaction_count: number;
        source: RecordedCoverageSource;
    };
    summary: Record<
        Currency,
        {
            net_spending_minor: string;
            income_minor: string;
            moved_to_savings_minor: string;
            debt_payments_made_minor: string;
            debt_payments_received_minor: string;
            borrowed_minor: string;
            lent_minor: string;
        }
    >;
    categorization: Record<
        Currency,
        {
            transaction_count: number;
            uncategorized_transaction_count: number;
            uncategorized_amount_minor: string;
            uncategorized_percentage: string;
        }
    >;
    filters: {
        category: string | null;
        day: string | null;
        focus: 'net_spending' | 'income' | 'savings' | null;
        merchant: string | null;
        attention: boolean;
        selected: number | null;
    };
    category_groups: BreakdownCategoryGroup[];
    category_groups_by_day: Record<string, BreakdownCategoryGroup[]>;
    attention_transaction_ids: number[];
    chart_granularity: 'day' | 'week' | 'month';
    days: BreakdownDay[];
    merchants: Array<{
        name: string;
        amount_minor: CurrencyAmounts;
        transaction_count: number;
    }>;
    transaction_days: BreakdownTransactionDay[];
    category_options: BreakdownCategoryOption[];
    income_source_options: Array<{
        value: IncomeSource;
        used: boolean;
    }>;
    today: string;
};
