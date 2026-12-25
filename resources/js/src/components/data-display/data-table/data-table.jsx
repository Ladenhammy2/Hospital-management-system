import { flexRender } from '@tanstack/react-table';
import { ChevronLeft, ChevronRight, Search } from 'lucide-react';
import { Button } from '@/src/components/ui/buttons';
import { EmptyState, LoadingState } from '@/src/components/ui/feedback';
import { Input } from '@/src/components/ui/inputs';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/src/components/ui/tables';
import { useDataTable } from '@/src/hooks/use-data-table';

/**
 * THE shared data table — EVERY list page must use this component so
 * search, sorting, pagination and empty states behave identically
 * across the system (project rule).
 *
 * Usage:
 *   const columns = [
 *     { accessorKey: 'name', header: 'Name' },
 *     { accessorKey: 'total', header: 'Total',
 *       cell: ({ getValue }) => formatCurrency(getValue()) },
 *   ];
 *   <DataTable columns={columns} data={patients} searchPlaceholder="Search patients…" />
 */
export function DataTable({
    data,
    columns,
    searchPlaceholder = 'Search…',
    searchable = true,
    toolbar,
    pageSize = 15,
    isLoading = false,
    emptyTitle,
    emptyDescription,
    /** Full custom empty-state element — overrides emptyTitle/
     *  emptyDescription (icon, action, richer copy). */
    empty,
    onRowClick,
}) {
    const { table, globalFilter, setGlobalFilter } = useDataTable({ data, columns, pageSize });
    const { pageIndex, pageSize: size } = table.getState().pagination;

    if (isLoading) return <LoadingState />;

    return (
        <div className="space-y-3">
            {(searchable || toolbar) && (
                <div className="flex items-center justify-between gap-3">
                    {searchable && (
                        <div className="relative w-72">
                            <Search className="absolute left-2.5 top-2.5 h-4 w-4 text-muted-foreground" />
                            <Input
                                value={globalFilter}
                                onChange={(e) => setGlobalFilter(e.target.value)}
                                placeholder={searchPlaceholder}
                                className="pl-8"
                            />
                        </div>
                    )}
                    {toolbar && <div className="flex items-center gap-2">{toolbar}</div>}
                </div>
            )}

            <div className="rounded-md border bg-card">
                <Table>
                    <TableHeader>
                        {table.getHeaderGroups().map((hg) => (
                            <TableRow key={hg.id}>
                                {hg.headers.map((header) => (
                                    <TableHead key={header.id}>
                                        {header.isPlaceholder
                                            ? null
                                            : flexRender(header.column.columnDef.header, header.getContext())}
                                    </TableHead>
                                ))}
                            </TableRow>
                        ))}
                    </TableHeader>
                    <TableBody>
                        {table.getRowModel().rows.length ? (
                            table.getRowModel().rows.map((row) => (
                                <TableRow
                                    key={row.id}
                                    data-state={row.getIsSelected() && 'selected'}
                                    className={onRowClick ? 'cursor-pointer' : undefined}
                                    onClick={() => onRowClick?.(row.original)}
                                >
                                    {row.getVisibleCells().map((cell) => (
                                        <TableCell key={cell.id}>
                                            {flexRender(cell.column.columnDef.cell, cell.getContext())}
                                        </TableCell>
                                    ))}
                                </TableRow>
                            ))
                        ) : (
                            <TableRow>
                                <TableCell colSpan={columns.length}>
                                    {empty ?? <EmptyState title={emptyTitle} description={emptyDescription} />}
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>

            <div className="flex items-center justify-between text-sm text-muted-foreground">
                <span>
                    {data?.length
                        ? `Showing ${pageIndex * size + 1}–${Math.min((pageIndex + 1) * size, table.getFilteredRowModel().rows.length)} of ${table.getFilteredRowModel().rows.length}`
                        : '0 records'}
                </span>
                <div className="flex items-center gap-2">
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() => table.previousPage()}
                        disabled={!table.getCanPreviousPage()}
                    >
                        <ChevronLeft /> Previous
                    </Button>
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() => table.nextPage()}
                        disabled={!table.getCanNextPage()}
                    >
                        Next <ChevronRight />
                    </Button>
                </div>
            </div>
        </div>
    );
}
