import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { Fragment } from 'react';

/** Shared breadcrumbs — items: [{ label, href? }] */
export function Breadcrumbs({ items = [] }) {
    if (!items.length) return null;
    return (
        <nav aria-label="Breadcrumb" className="flex items-center gap-1 text-sm text-muted-foreground">
            {items.map((item, i) => (
                <Fragment key={i}>
                    {i > 0 && <ChevronRight className="h-3.5 w-3.5" />}
                    {item.href ? (
                        <Link href={item.href} className="hover:text-foreground">
                            {item.label}
                        </Link>
                    ) : (
                        <span className="text-foreground">{item.label}</span>
                    )}
                </Fragment>
            ))}
        </nav>
    );
}
