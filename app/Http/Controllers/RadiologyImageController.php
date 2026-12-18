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

    private const DISK = 'local'; // storage/app/private — never web-served

    public function store(ImagingReport $report, Request $request)
    {
        abort_unless(ImagingReport::whereKey($report->id)->exists(), 404);

        $request->validate(['image' => ['required', 'file', 'max:'.self::MAX_KB]]);

        /** @var UploadedFile $file */
        $file = $request->file('image');
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
            throw ValidationException::withMessages([
                'image' => 'Unsupported file type — allowed: '.implode(', ', self::ALLOWED_EXTENSIONS),
            ]);
        }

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

        return back()->with('success', 'Image attached.');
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
