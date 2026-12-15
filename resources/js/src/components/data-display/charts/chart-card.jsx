import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/src/components/ui/cards';

/** Card wrapper around Recharts — all analytics panels use this shell. */
export function ChartCard({ title, description, children, className }) {
    return (
        <Card className={className}>
            <CardHeader>
                <CardTitle>{title}</CardTitle>
                {description && <CardDescription>{description}</CardDescription>}
            </CardHeader>
            <CardContent>{children}</CardContent>
        </Card>
    );
}
