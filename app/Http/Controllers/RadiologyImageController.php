<?php

namespace App\Http\Controllers;

use App\Models\ImagingReport;
use App\Models\ImagingReportImage;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RadiologyImageController extends Controller
{
    // V-upload — the allow-list is the contract: common image formats
    // plus DICOM (.dcm, often octet-stream) and PDF scans. Anything
    // else is refused before it touches the disk.
    private const ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'dcm', 'pdf'];

    private const MAX_KB = 20480; // 20 MB per file

    private const MAX_FILES = 20; // per request — a sane batch cap

    private const DISK = 'local'; // storage/app/private — never web-served

    /** B7.4 — attach one or more images in a single request: `image`
     *  (single, legacy) and `images[]` (batch) both land here. Every
     *  file passes the allow-list BEFORE anything writes — a bad
     *  extension aborts the whole batch. */
    public function store(ImagingReport $report, Request $request)
    {
        abort_unless(ImagingReport::whereKey($report->id)->exists(), 404);

        $request->validate([
            'image' => ['nullable', 'file', 'max:'.self::MAX_KB],
            'images' => ['nullable', 'array', 'max:'.self::MAX_FILES],
            'images.*' => ['file', 'max:'.self::MAX_KB],
        ]);

        /** @var UploadedFile[] $files */
        $files = collect($request->file('images', []))
            ->push($request->file('image'))
            ->filter()
            ->values();
        if ($files->isEmpty()) {
            throw ValidationException::withMessages(['image' => 'Pick at least one image.']);
        }

        // Every file must pass the allow-list — the first failure
        // names it; nothing writes on a bad batch.
        $bad = $files->filter(
            fn ($f) => ! in_array(strtolower($f->getClientOriginalExtension()), self::ALLOWED_EXTENSIONS, true)
        );
        if ($bad->isNotEmpty()) {
            // Key the error under the field that carried the bad file so the
            // form surfaces it in the right place.
            $key = ($request->file('image') && $bad->contains($request->file('image')))
                ? 'image' : 'images';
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
                "imaging/{$report->id}",
                \Illuminate\Support\Str::uuid().'.'.$ext,
                self::DISK,
            );

            $image = $report->images()->create([
                'path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime' => $file->getClientMimeType(),
                'size_bytes' => $file->getSize(),
                'uploaded_by' => $request->user()->id,
            ]);

            AuditLogger::record('create', $image, module: 'radiology', pageKey: 'B7.4',
                reason: "Uploaded {$image->original_name} to report v{$report->version}");
            $count++;
        }

        return back()->with('success', $count === 1 ? 'Image attached.' : "{$count} images attached.");
    }

    public function show(ImagingReportImage $image): StreamedResponse
    {
        abort_unless(ImagingReportImage::whereKey($image->id)->exists(), 404);
        abort_unless(Storage::disk(self::DISK)->exists($image->path), 404);

        AuditLogger::record('view', $image, module: 'radiology', pageKey: 'B7.4',
            reason: "Downloaded {$image->original_name}");

        // DICOM payloads aren't browser-renderable — force download; the
        // rest open inline for the desk preview.
        $disposition = str_ends_with(strtolower($image->original_name ?? ''), '.dcm')
            ? 'attachment' : 'inline';

        return Storage::disk(self::DISK)->response(
            $image->path,
            $image->original_name,
            ['Content-Type' => $image->mime ?: 'application/octet-stream'],
            $disposition,
        );
    }

    public function destroy(ImagingReportImage $image, Request $request)
    {
        abort_unless(ImagingReportImage::whereKey($image->id)->exists(), 404);

        // D-7 — soft-delete the record; the binary stays on the private
        // disk as part of the report's retained evidence.
        $image->delete();

        AuditLogger::record('delete', $image, module: 'radiology', pageKey: 'B7.4',
            reason: "Detached {$image->original_name} from report v{$image->report?->version}");

        return back()->with('success', 'Image detached.');
    }
}
