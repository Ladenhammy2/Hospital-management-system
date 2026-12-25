<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Services\AuditLogger;
use App\Services\DocumentUploadService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as BinaryResponse;

/** A1.11 — Hospital Profile. Single-record edit on the OWN company
 *  row only (the actor's tenant) — the `code` and `is_active` tenant
 *  keys are never editable here. The logo follows S-17: private disk
 *  via DocumentUploadService (extension + real-MIME allow-list), and
 *  is served only through the `logo()` stream — every authenticated
 *  member of the same company may read it since it heads printed
 *  receipts, but it never leaves the tenant boundary. */
class HospitalProfileController extends Controller
{
    private const FIELDS = ['name', 'email', 'phone', 'address',
        'registration_no', 'tagline', 'website', 'letterhead_footer'];

    private const MAX_LOGO_BYTES = 2 * 1024 * 1024;

    public function edit(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'security', pageKey: 'A1.11',
            reason: 'Hospital profile viewed');

        $company = $this->company($request);

        return Inertia::render('Settings/HospitalProfile', [
            'profile' => [
                ...$company->only(static::FIELDS),
                'code' => $company->code,
                'logo_url' => $company->logo_url,
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $company = $this->company($request);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'email' => ['nullable', 'email', 'max:191'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:500'],
            'registration_no' => ['nullable', 'string', 'max:100'],
            'tagline' => ['nullable', 'string', 'max:191'],
            'website' => ['nullable', 'url', 'max:191'],
            'letterhead_footer' => ['nullable', 'string', 'max:2000'],
            'logo' => ['nullable', 'file', 'max:2048'],
            'remove_logo' => ['nullable', 'boolean'],
        ]);

        $old = $company->only([...static::FIELDS, 'logo_path']);

        if ($request->hasFile('logo')) {
            try {
                $path = DocumentUploadService::store(
                    $request->file('logo'), 'logos', static::MAX_LOGO_BYTES);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(['logo' => $e->errors()['file'] ?? 'Invalid logo file.']);
            }
            $this->deleteLogoFile($company->logo_path);
            $company->logo_path = $path;
        } elseif ($request->boolean('remove_logo')) {
            $this->deleteLogoFile($company->logo_path);
            $company->logo_path = null;
        }

        $company->fill(collect($data)->only(static::FIELDS)->all());
        $company->save();

        AuditLogger::record('update', $company,
            old: $old,
            new: $company->only([...static::FIELDS, 'logo_path']),
            module: 'security', pageKey: 'A1.11',
            reason: 'Hospital profile updated');

        return back()->with('success', 'Hospital profile updated.');
    }

    /** Authorised stream for the own-company logo — private disk, so
     *  no web-root path ever exists (S-17). Auth'd users only ever
     *  reach their own company's asset. */
    public function logo(Request $request): BinaryResponse
    {
        $company = $this->company($request);
        abort_unless($company->logo_path, 404);
        abort_unless(Storage::disk('private')->exists($company->logo_path), 404);

        return Storage::disk('private')->response(
            $company->logo_path,
            $company->name.' logo',
            ['Cache-Control' => 'private, max-age=3600']
        );
    }

    private function company(Request $request): Company
    {
        return Company::findOrFail($request->user()->company_id);
    }

    private function deleteLogoFile(?string $path): void
    {
        if ($path && Storage::disk('private')->exists($path)) {
            Storage::disk('private')->delete($path);
        }
    }
}
