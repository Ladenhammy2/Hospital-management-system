<?php

namespace App\Http\Controllers;

use App\Models\Patient;
use App\Models\PatientDocument;
use App\Services\AuditLogger;
use App\Services\DocumentUploadService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** B1.7 — patient photo + documents. Files live on the private disk
 *  (V-7) and are served ONLY through these permission-gated routes —
 *  never a public path. Records resolve through the tenant scopes
 *  inside the method (S-5). */
class PatientDocumentController extends Controller
{
    protected function findPatient(mixed $id): Patient
    {
        return Patient::query()->findOrFail($id);
    }

    /** Document must belong to THIS patient — IDOR guard. */
    protected function findDocument(Patient $patient, mixed $docId): PatientDocument
    {
        return $patient->documents()->findOrFail($docId);
    }

    /** Inline photo stream — no audit: it rides on the audited page
     *  load (U-2). */
    public function photo($id): StreamedResponse
    {
        $patient = $this->findPatient($id);

        abort_unless($patient->photo_path && Storage::disk('private')->exists($patient->photo_path), 404);

        return Storage::disk('private')->response($patient->photo_path);
    }

    /** Replace the profile photo — the old file is deleted from the
     *  private disk once the new one is stored. */
    public function updatePhoto(Request $request, $id): RedirectResponse
    {
        $patient = $this->findPatient($id);

        $data = $request->validate([
            'photo' => ['required', 'file', 'max:5120'],
        ]);

        $old = $patient->photo_path;
        $patient->photo_path = DocumentUploadService::store($data['photo'], 'patient-photos');
        $patient->save();

        if ($old && $old !== $patient->photo_path) {
            Storage::disk('private')->delete($old);
        }

        AuditLogger::record('update', $patient,
            old: ['photo' => (bool) $old], new: ['photo' => true],
            module: 'patients', pageKey: 'B1.7', reason: 'Photo replaced');

        return back()->with('success', 'Photo updated.');
    }

    /** Documents page — list read audited (U-2). */
    public function index($id): Response
    {
        $patient = $this->findPatient($id);

        AuditLogger::record('view', $patient, module: 'patients', pageKey: 'B1.7',
            reason: 'Documents viewed');

        $docs = $patient->documents()->with('uploader:id,name')
            ->latest()->get()
            ->map(fn (PatientDocument $d) => [
                'id' => $d->id,
                'doc_type' => $d->doc_type,
                'type_label' => $d->typeLabel(),
                'title' => $d->title,
                'notes' => $d->notes,
                'original_name' => $d->original_name,
                'mime' => $d->mime,
                'size' => $d->size,
                'uploaded_by' => $d->uploader?->name,
                'created_at' => $d->created_at?->toIso8601String(),
            ]);

        return Inertia::render('Patients/Documents', [
            'patient' => [
                'id' => $patient->id,
                'mrn' => $patient->mrn,
                'name' => $patient->fullName(),
                'has_photo' => $patient->photo_path !== null,
            ],
            'documents' => $docs,
            'docTypes' => collect(PatientDocument::TYPES)
                ->map(fn ($label, $key) => ['id' => $key, 'name' => $label])->values(),
        ]);
    }

    public function store(Request $request, $id): RedirectResponse
    {
        $patient = $this->findPatient($id);

        $data = $request->validate([
            'file' => ['required', 'file'],
            'doc_type' => ['required', Rule::in(array_keys(PatientDocument::TYPES))],
            'title' => ['required', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $file = $data['file'];
        $path = DocumentUploadService::store($file, 'patient-documents');

        $doc = $patient->documents()->create([
            'doc_type' => $data['doc_type'],
            'title' => trim($data['title']),
            'notes' => isset($data['notes']) ? trim($data['notes']) : null,
            'path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime' => $file->getMimeType(),
            'size' => $file->getSize(),
            'uploaded_by' => $request->user()->id,
        ]);

        AuditLogger::record('create', $doc,
            new: $doc->only(['doc_type', 'title', 'original_name', 'size']) + ['patient' => $patient->mrn],
            module: 'patients', pageKey: 'B1.7');

        return back()->with('success', "Document “{$doc->title}” uploaded.");
    }

    /** Gated download — the only way file bytes leave the private
     *  disk. Inline for pdf/images so the page can render previews;
     *  audited as a record read (U-2). */
    public function download($id, $doc): StreamedResponse
    {
        $patient = $this->findPatient($id);
        $document = $this->findDocument($patient, $doc);

        abort_unless(Storage::disk('private')->exists($document->path), 404);

        AuditLogger::record('view', $document, module: 'patients', pageKey: 'B1.7',
            reason: 'Downloaded '.$document->title);

        return Storage::disk('private')->response(
            $document->path,
            $document->original_name,
            ['Content-Type' => $document->mime]
        );
    }

    /** Soft delete — the file stays on disk for retention (D-7); the
     *  row is hidden and the action audited. */
    public function destroy($id, $doc): RedirectResponse
    {
        $patient = $this->findPatient($id);
        $document = $this->findDocument($patient, $doc);

        $document->delete();

        AuditLogger::record('delete', $document,
            old: $document->only(['doc_type', 'title', 'original_name']) + ['patient' => $patient->mrn],
            module: 'patients', pageKey: 'B1.7');

        return back()->with('success', "Document “{$document->title}” deleted.");
    }
}
