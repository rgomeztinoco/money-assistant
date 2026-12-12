import { Link } from '@inertiajs/react';
import { addMonths, format, parseISO } from 'date-fns';
import { CalendarRange, ChevronLeft, ChevronRight } from 'lucide-react';
import { useState } from 'react';
import { PeriodNavigation } from '@/components/period-controls';
import { Button } from '@/components/ui/button';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { index as budgetsIndex } from '@/routes/budgets';
import type { Currency } from '@/types';

export function MonthControls({
    month,
    currentMonth,
    currency,
}: {
    month: string;
    currentMonth: string;
    currency: Currency;
}) {
    const selected = parseISO(`${month}-01`);
    const [year, setYear] = useState(selected.getFullYear());
    const [open, setOpen] = useState(false);
    const href = (month: string) =>
        budgetsIndex.url({ query: { month, currency } });

    return (
        <div
            className="flex min-w-0 items-center justify-end gap-1"
            data-test="period-controls"
        >
            <PeriodNavigation
                unit="month"
                label={format(selected, 'MMMM yyyy')}
                href={(direction) => {
                    const target = addMonths(selected, direction);

                    return target.getFullYear() < 1 ||
                        target.getFullYear() > 9999
                        ? null
                        : href(format(target, 'yyyy-MM'));
                }}
            />
            <Button asChild variant="outline" size="sm">
                <Link href={href(currentMonth)}>This month</Link>
            </Button>
            <Popover
                open={open}
                onOpenChange={(next) => {
                    if (next) {
                        setYear(selected.getFullYear());
                    }

                    setOpen(next);
                }}
            >
                <PopoverTrigger
                    render={
                        <Button
                            variant="outline"
                            size="icon"
                            className="size-8 shrink-0"
                            aria-label="Choose month"
                        />
                    }
                >
                    <CalendarRange />
                </PopoverTrigger>
                <PopoverContent align="end">
                    <div className="flex items-center justify-between">
                        <Button
                            size="icon"
                            variant="ghost"
                            aria-label="Previous year"
                            disabled={year <= 1}
                            onClick={() => setYear(year - 1)}
                        >
                            <ChevronLeft />
                        </Button>
                        <span className="font-medium tabular-nums">{year}</span>
                        <Button
                            size="icon"
                            variant="ghost"
                            aria-label="Next year"
                            disabled={year >= 9999}
                            onClick={() => setYear(year + 1)}
                        >
                            <ChevronRight />
                        </Button>
                    </div>
                    <div className="grid grid-cols-3 gap-1">
                        {Array.from({ length: 12 }, (_, index) => {
                            const value = `${String(year).padStart(4, '0')}-${String(index + 1).padStart(2, '0')}`;
                            const date = parseISO(`${value}-01`);

                            return (
                                <Button
                                    key={value}
                                    asChild
                                    variant={
                                        month === value ? 'secondary' : 'ghost'
                                    }
                                    size="sm"
                                >
                                    <Link
                                        href={href(value)}
                                        aria-label={format(date, 'MMMM yyyy')}
                                        onClick={() => setOpen(false)}
                                    >
                                        {format(date, 'MMM')}
                                    </Link>
                                </Button>
                            );
                        })}
                    </div>
                </PopoverContent>
            </Popover>
        </div>
    );
}
