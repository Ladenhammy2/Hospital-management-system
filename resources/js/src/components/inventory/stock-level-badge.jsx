import { Badge } from '@/src/components/ui/badges';

/** Inventory stock indicator — out/low/in-stock from reorder level. */
export function StockLevelBadge({ quantity, reorderLevel = 10 }) {
    if (quantity <= 0) return <Badge variant="destructive">Out of stock</Badge>;
    if (quantity <= reorderLevel) return <Badge variant="warning">Low — {quantity} left</Badge>;
    return <Badge variant="success">{quantity} in stock</Badge>;
}
