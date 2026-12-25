<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\StreamsCsv;
use App\Models\PrintTemplate;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A1.10 — Print Templates. The document-type catalogue is fixed by
 *  code (PrintTemplate::DOC_TYPES); admins configure the furniture for
 *  each type — upsert only, never arbitrary types or deletes. A type
 *  with no configured row keeps the page's built-in layout. */
class PrintTemplateController extends Controller
{
    use StreamsCsv;

    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'security', pageKey: 'A1.10',
            reason: 'Print templates viewed');

        return Inertia::render('Settings/PrintTemplates', [
            'rows' => $this->rows($request->user()->company_id),
        ]);
    }

    public function update(Request $request, string $documentType): RedirectResponse
    {
        abort_unless(array_key_exists($documentType, PrintTemplate::DOC_TYPES), 404);

        $data = $request->validate([
            'show_logo' => ['required', 'boolean'],
            'header_line' => ['nullable', 'string', 'max:191'],
            'footer_line' => ['nullable', 'string', 'max:191'],
            'terms_text' => ['nullable', 'string', 'max:2000'],
        ]);

        $tpl = PrintTemplate::withTrashed()
            ->firstOrNew(['document_type' => $documentType]);
        if ($tpl->trashed()) {
            $tpl->restore();
        }

        $old = $tpl->exists ? $tpl->only(['show_logo', 'header_line', 'footer_line', 'terms_text']) : null;
        $tpl->fill([
            'show_logo' => $data['show_logo'],
            'header_line' => $data['header_line'] ?? null,
            'footer_line' => $data['footer_line'] ?? null,
            'terms_text' => $data['terms_text'] ?? null,
        ])->save();

        AuditLogger::record($old ? 'update' : 'create', $tpl, old: $old ?? [],
            new: $tpl->only(['show_logo', 'header_line', 'footer_line', 'terms_text']),
            module: 'security', pageKey: 'A1.10',
            reason: "Print template {$documentType} configured");

        return back()->with('success', 'Template for '.PrintTemplate::DOC_TYPES[$documentType].' saved.');
    }

    /** Clearing a type back to built-in defaults (void). */
    public function destroy(string $documentType): RedirectResponse
    {
        abort_unless(array_key_exists($documentType, PrintTemplate::DOC_TYPES), 404);

        $tpl = PrintTemplate::where('document_type', $documentType)->firstOrFail();
        $old = $tpl->only(['show_logo', 'header_line', 'footer_line', 'terms_text']);
        $tpl->delete();

        AuditLogger::record('void', $tpl, old: $old, module: 'security', pageKey: 'A1.10',
            reason: "Print template {$documentType} reset to default");

        return back()->with('success', 'Template reset — the built-in layout now applies.');
    }

    public function export(Request $request): StreamedResponse
    {
        AuditLogger::record('export', null, new: ['rows' => count(PrintTemplate::DOC_TYPES)],
            module: 'security', pageKey: 'A1.10', reason: 'Print templates exported');

        return $this->streamCsv('print-templates.csv', [
            ['document_type', 'label', 'configured', 'show_logo', 'header_line', 'footer_line', 'terms_text'],
            ...$this->rows($request->user()->company_id)->map(fn ($r) => [
                $r['document_type'], $r['label'], $r['configured'] ? 'yes' : 'no',
                $r['show_logo'] ? 'yes' : 'no', $r['header_line'], $r['footer_line'], $r['terms_text'],
            ]),
        ]);
    }

    protected function rows(?int $companyId)
    {
        $configured = PrintTemplate::all()->keyBy('document_type');

        return collect(PrintTemplate::DOC_TYPES)->map(fn ($label, $type) => [
            'document_type' => $type,
            'label' => $label,
            'configured' => $configured->has($type),
            'show_logo' => $configured[$type]->show_logo ?? true,
            'header_line' => $configured[$type]->header_line ?? null,
            'footer_line' => $configured[$type]->footer_line ?? null,
            'terms_text' => $configured[$type]->terms_text ?? null,
        ])->values();
    }
}
