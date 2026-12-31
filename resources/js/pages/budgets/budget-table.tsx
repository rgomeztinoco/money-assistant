import { CornerDownRight, MoreHorizontal } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatMinorUnits } from '@/lib/format-minor-units';
import { cn } from '@/lib/utils';
import type { Currency } from '@/types';
import { BudgetProgress } from './budget-details';
import type { Budget, CategoryReport } from './index';

function BudgetRow({
    budget,
    currency,
    selected,
    nested,
    onSelect,
    onEdit,
    onRemove,
}: {
    budget: Budget;
    currency: Currency;
    selected: boolean;
    nested: boolean;
    onSelect: () => void;
    onEdit: () => void;
    onRemove: () => void;
}) {
    const spent = formatMinorUnits(budget.actual_minor, currency);
    const limit = formatMinorUnits(budget.limit_minor, currency);

    return (
        <TableRow
            data-test="budget-row"
            data-state={selected ? 'selected' : undefined}
        >
            <TableCell className="py-3 pl-4 whitespace-normal">
                <div className="relative flex items-start gap-1.5">
                    {nested && (
                        <CornerDownRight
                            className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                            aria-hidden
                        />
                    )}
                    <div className="grid min-w-0 flex-1 gap-1.5">
                        <button
                            type="button"
                            className="cursor-pointer text-left font-medium wrap-anywhere underline-offset-4 after:absolute after:inset-0 hover:underline"
                            aria-pressed={selected}
                            aria-label={`Show budget for ${budget.category.path}`}
                            onClick={onSelect}
                        >
                            {nested
                                ? budget.category.name
                                : budget.category.path}
                        </button>
                        {budget.id < 0 && (
                            <Badge variant="outline">
                                From recurring payments
                            </Badge>
                        )}
                        {budget.category.archived && (
                            <Badge variant="outline">Archived</Badge>
                        )}
                        <div className="type-meta wrap-anywhere tabular-nums sm:hidden">
                            {spent} of {limit}
                        </div>
                        <BudgetProgress
                            amounts={budget}
                            currency={currency}
                            label={budget.category.path}
                        />
                    </div>
                </div>
            </TableCell>
            <TableCell className="hidden text-right wrap-anywhere whitespace-normal tabular-nums sm:table-cell">
                {spent}
            </TableCell>
            <TableCell className="hidden text-right wrap-anywhere whitespace-normal tabular-nums sm:table-cell">
                {limit}
            </TableCell>
            <TableCell
                className={cn(
                    'text-right font-medium wrap-anywhere whitespace-normal tabular-nums',
                    BigInt(budget.available_minor) < 0n && 'text-destructive',
                )}
            >
                {formatMinorUnits(budget.available_minor, currency)}
                {BigInt(budget.planned_minor) > 0n && (
                    <p className="type-meta text-muted-foreground">
                        {formatMinorUnits(budget.planned_minor, currency)}{' '}
                        reserved
                    </p>
                )}
            </TableCell>
            <TableCell className="text-right">
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button
                            variant="ghost"
                            size="icon"
                            aria-label={`Actions for ${budget.category.path}`}
                        >
                            <MoreHorizontal />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        <DropdownMenuGroup>
                            <DropdownMenuItem onSelect={onEdit}>
                                {budget.id < 0 ? 'Set limit' : 'Edit limit'}
                            </DropdownMenuItem>
                            {Object.values(budget.monthly).some(
                                (row) => row.id > 0,
                            ) && (
                                <DropdownMenuItem
                                    variant="destructive"
                                    onSelect={onRemove}
                                >
                                    Remove limit
                                </DropdownMenuItem>
                            )}
                        </DropdownMenuGroup>
                    </DropdownMenuContent>
                </DropdownMenu>
            </TableCell>
        </TableRow>
    );
}

export function BudgetTable({
    budgets,
    unbudgeted,
    currency,
    selectedId,
    onSelect,
    onEdit,
    onRemove,
    onAdd,
}: {
    budgets: Budget[];
    unbudgeted: CategoryReport[];
    currency: Currency;
    selectedId: number | null;
    onSelect: (id: number) => void;
    onEdit: (budget: Budget) => void;
    onRemove: (budget: Budget) => void;
    onAdd: (id: number) => void;
}) {
    const visibleIds = new Set(budgets.map((budget) => budget.id));
    const starting = budgets.length === 0;

    return (
        <div
            className="min-h-0 flex-1 overflow-auto [&>[data-slot=table-container]]:overflow-visible"
            data-test="budget-scroll"
        >
            <Table
                className="table-fixed"
                aria-label={
                    starting ? 'Spending by category' : 'Category budgets'
                }
            >
                <TableHeader className="sticky top-0 z-10 bg-card">
                    <TableRow>
                        <TableHead className="pl-4">Category</TableHead>
                        <TableHead
                            className={cn(
                                'w-24 text-right',
                                starting ? 'sm:w-36' : 'hidden sm:table-cell',
                            )}
                        >
                            Budget used
                        </TableHead>
                        {!starting && (
                            <>
                                <TableHead className="hidden w-24 text-right sm:table-cell">
                                    Limit
                                </TableHead>
                                <TableHead className="w-24 text-right sm:w-28">
                                    Remaining
                                </TableHead>
                            </>
                        )}
                        <TableHead className={starting ? 'w-28' : 'w-14'}>
                            <span className="sr-only">Actions</span>
                        </TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {budgets.map((budget) => (
                        <BudgetRow
                            key={budget.id}
                            budget={budget}
                            currency={currency}
                            nested={
                                budget.category.parent_budget_id !== null &&
                                visibleIds.has(budget.category.parent_budget_id)
                            }
                            selected={budget.category.id === selectedId}
                            onSelect={() => onSelect(budget.category.id)}
                            onEdit={() => onEdit(budget)}
                            onRemove={() => onRemove(budget)}
                        />
                    ))}
                    {!starting && unbudgeted.length > 0 && (
                        <TableRow>
                            <TableCell
                                colSpan={5}
                                className="bg-muted/50 pl-4 type-meta"
                            >
                                Without a limit
                            </TableCell>
                        </TableRow>
                    )}
                    {unbudgeted.map(
                        ({ category, actual_minor, uncovered_minor }) => (
                            <TableRow
                                key={category.id}
                                data-state={
                                    selectedId === category.id
                                        ? 'selected'
                                        : undefined
                                }
                            >
                                <TableCell className="pl-4 font-medium wrap-anywhere whitespace-normal">
                                    <button
                                        type="button"
                                        className="cursor-pointer text-left underline-offset-4 hover:underline"
                                        aria-label={`Show budget for ${category.path}`}
                                        aria-pressed={
                                            selectedId === category.id
                                        }
                                        onClick={() => onSelect(category.id)}
                                    >
                                        {category.path}
                                    </button>
                                    {uncovered_minor !== undefined &&
                                        uncovered_minor !== actual_minor && (
                                            <div className="type-meta">
                                                {formatMinorUnits(
                                                    uncovered_minor ?? '0',
                                                    currency,
                                                )}{' '}
                                                uncovered
                                            </div>
                                        )}
                                    {!starting && (
                                        <div className="type-meta tabular-nums sm:hidden">
                                            {formatMinorUnits(
                                                actual_minor,
                                                currency,
                                            )}{' '}
                                            spent
                                        </div>
                                    )}
                                </TableCell>
                                <TableCell
                                    className={cn(
                                        'text-right wrap-anywhere whitespace-normal tabular-nums',
                                        !starting && 'hidden sm:table-cell',
                                    )}
                                >
                                    {formatMinorUnits(actual_minor, currency)}
                                </TableCell>
                                <TableCell
                                    colSpan={starting ? 1 : 3}
                                    className="pr-4 text-right"
                                >
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        aria-label={`Set limit for ${category.path}`}
                                        onClick={() => onAdd(category.id)}
                                    >
                                        Set limit
                                    </Button>
                                </TableCell>
                            </TableRow>
                        ),
                    )}
                </TableBody>
            </Table>
        </div>
    );
}
