import { Upload } from 'lucide-react';
import { useRef } from 'react';
import { Button } from '@/src/components/ui/buttons';

/** File upload drop-zone — lab reports, scans, patient attachments. */
export function DocumentUpload({ onFiles, accept, multiple = true, label = 'Upload documents' }) {
    const inputRef = useRef(null);

    return (
        <div
            className="flex cursor-pointer flex-col items-center justify-center gap-2 rounded-lg border-2 border-dashed p-6 text-muted-foreground transition-colors hover:border-primary/50"
            onClick={() => inputRef.current?.click()}
            onDragOver={(e) => e.preventDefault()}
            onDrop={(e) => {
                e.preventDefault();
                onFiles?.([...e.dataTransfer.files]);
            }}
        >
            <Upload className="h-6 w-6" />
            <p className="text-sm">{label}</p>
            <p className="text-xs">Drag & drop or click to browse</p>
            <Button type="button" variant="outline" size="sm">Browse</Button>
            <input
                ref={inputRef}
                type="file"
                className="hidden"
                accept={accept}
                multiple={multiple}
                onChange={(e) => onFiles?.([...e.target.files])}
            />
        </div>
    );
}
