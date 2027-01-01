import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

const pageSize = 5;

export function PlanningList<T>({
    items,
    label,
    searchText,
    children,
}: {
    items: T[];
    label: string;
    searchText: (item: T) => string;
    children: (page: T[]) => ReactNode;
}) {
    const [query, setQuery] = useState('');
    const [page, setPage] = useState(0);
    const term = query.trim().toLocaleLowerCase();
    const matches = term
        ? items.filter((item) =>
              searchText(item).toLocaleLowerCase().includes(term),
          )
        : items;
    const pages = Math.ceil(matches.length / pageSize);
    const current = Math.max(0, Math.min(page, pages - 1));
    const start = current * pageSize;
    const end = Math.min(start + pageSize, matches.length);

    return (
        <div className="grid min-w-0 gap-2">
            {(items.length > pageSize || query) && (
                <div className="flex flex-wrap items-center gap-2">
                    <Input
                        type="search"
                        className="h-8 min-w-28 flex-1"
                        aria-label={`Search ${label}`}
                        placeholder={`Search ${label}`}
                        value={query}
                        onChange={(event) => {
                            setQuery(event.target.value);
                            setPage(0);
                        }}
                        onKeyDown={(event) => {
                            if (event.key === 'Enter') {
                                event.preventDefault();
                            }
                        }}
                    />
                    <div className="flex items-center gap-1">
                        <span
                            className="mr-1 type-meta whitespace-nowrap tabular-nums"
                            aria-live="polite"
                        >
                            {matches.length
                                ? `${start + 1}–${end} of ${matches.length}`
                                : 'No matches'}
                        </span>
                        <Button
                            type="button"
                            size="icon"
                            className="size-8"
                            variant="outline"
                            aria-label={`Previous ${label}`}
                            disabled={current === 0}
                            onClick={() => setPage(current - 1)}
                        >
                            <ChevronLeft />
                        </Button>
                        <Button
                            type="button"
                            size="icon"
                            className="size-8"
                            variant="outline"
                            aria-label={`Next ${label}`}
                            disabled={current + 1 >= pages}
                            onClick={() => setPage(current + 1)}
                        >
                            <ChevronRight />
                        </Button>
                    </div>
                </div>
            )}
            {children(matches.slice(start, end))}
        </div>
    );
}
