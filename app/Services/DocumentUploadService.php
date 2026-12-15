<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Secure upload pipeline — allow-list extension + real MIME sniffing,
 * size cap, random storage name, private disk (never under web root).
 * Serving happens through an authorised route, never a public path.
 */
class DocumentUploadService
{
    /** extension => allowed real MIME types */
    protected const ALLOWED = [
        'pdf' => ['application/pdf'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'dcm' => ['application/dicom', 'application/octet-stream'],
    ];

    protected const MAX_BYTES = 10 * 1024 * 1024; // 10 MB default

    /**
     * @throws ValidationException
     */
    public static function store(UploadedFile $file, string $directory = 'documents', ?int $maxBytes = null): string
    {
        $maxBytes ??= (int) \App\Models\Setting::get('uploads.max_bytes', static::MAX_BYTES);

        $extension = strtolower((string) $file->getClientOriginalExtension());

        if (! array_key_exists($extension, static::ALLOWED)) {
            throw ValidationException::withMessages(['file' => 'This file type is not allowed.']);
        }

        if ($file->getSize() > $maxBytes) {
            throw ValidationException::withMessages(['file' => 'The file exceeds the maximum allowed size.']);
        }

        // Real content sniffing — never trust the client-declared type.
        $mime = $file->getMimeType();

        if (! in_array($mime, static::ALLOWED[$extension], true)) {
            throw ValidationException::withMessages(['file' => 'The file content does not match its extension.']);
        }

        $name = Str::random(40).'.'.$extension;

        return $file->storeAs($directory, $name, 'private');
    }

    public static function path(string $relative): string
    {
        return \Illuminate\Support\Facades\Storage::disk('private')->path($relative);
    }
}
