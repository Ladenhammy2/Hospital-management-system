import { Download, FileText } from 'lucide-react';
import { Button } from '@/src/components/ui/buttons';
import { formatDate } from '@/src/lib/formatters';

/** Single document row/card — name, type, date, download action. */
export function DocumentCard({ document }) {
    return (
        <div className="flex items-center justify-between rounded-md border p-3">
            <div className="flex items-center gap-3">
                <FileText className="h-5 w-5 text-muted-foreground" />
                <div>
                    <p className="text-sm font-medium">{document.name}</p>
                    <p className="text-xs text-muted-foreground">
                        {document.type} · {formatDate(document.created_at)}
                    </p>
                </div>
            </div>
            <Button variant="ghost" size="icon" asChild>
                <a href={document.url} download aria-label="Download">
                    <Download />
                </a>
            </Button>
        </div>
    );
}
