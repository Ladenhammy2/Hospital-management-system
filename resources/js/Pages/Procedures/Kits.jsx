import { Link } from '@inertiajs/react';
import { PackagePlus } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { DataTable } from '@/src/components/data-display/data-table';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { usePermissions } from '@/src/hooks/use-permissions';
import { url } from '@/src/lib/url';

/** B4.10 — consumable-kit index: which procedures carry a materials
 *  kit (the complete dialog prefills from it). Rows open the kit
 *  editor. */
export default function Kits({ procedures = [] }) {
    const { can } = usePermissions();

    const columns = [
        { accessorKey: 'name', header: 'Procedure' },
        { accessorKey: 'code', header: 'Code' },
        {
            accessorKey: 'category', header: 'Category',
            cell: ({ row }) => row.original.category
                ? <Badge variant="outline" className="text-[10px] capitalize">{row.original.category.replace('_', ' ')}</Badge>
                : '—',
        },
        {
            accessorKey: 'kit_size', header: 'Kit lines',
            cell: ({ row }) => row.original.kit_size > 0
                ? <Badge variant="secondary" className="text-[10px]">{row.original.kit_size}</Badge>
                : <span className="text-xs text-muted-foreground">none</span>,
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => (
                <div className="flex justify-end">
                    <Button size="sm" variant={row.original.kit_size > 0 ? 'outline' : 'default'} asChild>
                        <Link href={url(`procedure-room/kits/${row.original.id}`)}>
                            <PackagePlus className="h-4 w-4" /> {row.original.kit_size > 0 ? 'Edit kit' : 'Set up kit'}
                        </Link>
                    </Button>
                </div>
            ),
        },
    ];

    return (
        <AppLayout
            title="Consumable kits"
            description="The materials map per procedure — the room's complete dialog prefills usage from these lines."
            breadcrumbs={[
                { label: 'Procedures' },
                { label: 'Room worklist', href: url('procedure-room') },
                { label: 'Consumable kits' },
            ]}
        >
            <DataTable
                columns={columns}
                data={procedures}
                pageSize={15}
                searchPlaceholder="Search procedure…"
            />
        </AppLayout>
    );
}
