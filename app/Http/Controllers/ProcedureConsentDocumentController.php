<?php

namespace App\Http\Controllers;

use App\Models\ProcedureConsentDocument;
use App\Models\ProcedureOrderItem;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** B4.11 — scanned consent forms on a procedure line. Uploads pass a
 *  strict allow-list before anything touches the private disk; every
 *  binding is re-verified post-tenant (S-7); downloads are routed,
 *  audited, never a public path. Soft-delete keeps the binary as
 *  retained evidence (D-7). */
class ProcedureConsentDocumentController extends Controller
{
    // V-upload — consent scans: photos of the signed form and PDF
    // exports. Nothing else is allowed before it hits the disk.
    private const ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];

    private const MAX_KB = 10240; // 10 MB per file

    private const MAX_FILES = 10; // per request — a multi-page scan

    private const DISK = 'local'; // storage/app/private — never web-served

    /** Attach one or more consent documents to an item — `document`
     *  (single) and `documents[]` (batch) both land here. A bad file
     *  aborts the whole batch before anything writes. */
    public function store(ProcedureOrderItem $item, Request $request)
    {
        abort_unless(ProcedureOrderItem::whereKey($item->id)->exists(), 404);   // S-7

        $request->validate([
            'document' => ['nullable', 'file', 'max:'.self::MAX_KB],
            'documents' => ['nullable', 'array', 'max:'.self::MAX_FILES],
            'documents.*' => ['file', 'max:'.self::MAX_KB],
        ]);

        /** @var UploadedFile[] $files */
        $files = collect($request->file('documents', []))
            ->push($request->file('document'))
            ->filter()
            ->values();
        if ($files->isEmpty()) {
            throw ValidationException::withMessages(['document' => 'Pick at least one file.']);
        }

        $bad = $files->filter(
            fn ($f) => ! in_array(strtolower($f->getClientOriginalExtension()), self::ALLOWED_EXTENSIONS, true)
        );
        if ($bad->isNotEmpty()) {
            $key = ($request->file('document') && $bad->contains($request->file('document')))
                ? 'document' : 'documents';
            throw ValidationException::withMessages([
                $key => 'Unsupported file type ('.$bad->map(
                    fn ($f) => $f->getClientOriginalName())->implode(', ')
                    .') — allowed: '.implode(', ', self::ALLOWED_EXTENSIONS),
            ]);
        }

        $count = 0;
        foreach ($files as $file) {
            $ext = strtolower($file->getClientOriginalExtension());
            $path = $file->storeAs(
                "consents/{$item->id}",
                \Illuminate\Support\Str::uuid().'.'.$ext,
                self::DISK,
            );

            $doc = $item->consentDocuments()->create([
                'path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime' => $file->getClientMimeType(),
                'size_bytes' => $file->getSize(),
                'uploaded_by' => $request->user()->id,
            ]);

            AuditLogger::record('create', $doc, module: 'procedures', pageKey: 'B4.11',
                reason: "Uploaded consent scan {$doc->original_name} on {$item->procedure?->name}");
            $count++;
        }

        return back()->with('success', $count === 1 ? 'Consent form attached.' : "{$count} consent files attached.");
    }

    /** Open/download a consent document — inline for browser types. */
    public function show(ProcedureConsentDocument $doc): StreamedResponse
    {
        abort_unless(ProcedureConsentDocument::whereKey($doc->id)->exists(), 404);   // S-7
        abort_unless(Storage::disk(self::DISK)->exists($doc->path), 404);

        AuditLogger::record('view', $doc, module: 'procedures', pageKey: 'B4.11',
            reason: "Opened consent scan {$doc->original_name}");

        return Storage::disk(self::DISK)->response(
            $doc->path,
            $doc->original_name,
            ['Content-Type' => $doc->mime ?: 'application/octet-stream'],
            'inline',
        );
    }

    /** Detach — soft delete; the binary stays as retained evidence. */
    public function destroy(ProcedureConsentDocument $doc, Request $request)
    {
        abort_unless(ProcedureConsentDocument::whereKey($doc->id)->exists(), 404);   // S-7

        $doc->delete();

        AuditLogger::record('delete', $doc, module: 'procedures', pageKey: 'B4.11',
            reason: "Detached consent scan {$doc->original_name}");

        return back()->with('success', 'Consent document detached.');
    }
}
