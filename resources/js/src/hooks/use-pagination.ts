import { useMemo, useState } from 'react';

/** Client-side pagination state for the shared DataTable. */
export function usePagination(initial = { pageIndex: 0, pageSize: 15 }) {
    const [pagination, setPagination] = useState(initial);

    const { pageIndex, pageSize } = pagination;

    return useMemo(
        () => ({
            pagination,
            setPagination,
            pageIndex,
            pageSize,
            nextPage: () => setPagination((p) => ({ ...p, pageIndex: p.pageIndex + 1 })),
            previousPage: () => setPagination((p) => ({ ...p, pageIndex: Math.max(0, p.pageIndex - 1) })),
            reset: () => setPagination(initial),
        }),
        [pagination]
    );
}
