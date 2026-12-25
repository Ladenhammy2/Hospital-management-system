<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\StreamsCsv;
use App\Models\NotificationTemplate;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A1.8 — Notification Templates. The key catalogue is fixed by code
 *  (NotificationTemplate::KEYS); admins configure the message text
 *  per key — upsert only. A key with no active row falls back to the
 *  producer's built-in wording. */
class NotificationTemplateController extends Controller
{
    use StreamsCsv;

    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'security', pageKey: 'A1.8',
            reason: 'Notification templates viewed');

        return Inertia::render('Settings/NotificationTemplates', [
            'rows' => $this->rows(),
            'catalogue' => NotificationTemplate::KEYS,
        ]);
    }

    public function update(Request $request, string $key): RedirectResponse
    {
        abort_unless(array_key_exists($key, NotificationTemplate::KEYS), 404);
        $meta = NotificationTemplate::KEYS[$key];

        $data = $request->validate([
            'subject' => [$meta['subject'] ? 'required' : 'nullable', 'string', 'max:191'],
            'body' => ['required', 'string', 'max:2000'],
            'is_active' => ['required', 'boolean'],
        ]);

        $tpl = NotificationTemplate::withTrashed()
            ->firstOrNew(['template_key' => $key]);
        if ($tpl->trashed()) {
            $tpl->restore();
        }

        $old = $tpl->exists ? $tpl->only(['subject', 'body', 'is_active']) : null;
        $tpl->fill([
            'subject' => $meta['subject'] ? ($data['subject'] ?? null) : null,
            'body' => $data['body'],
            'is_active' => $data['is_active'],
            'channel' => $meta['channel'],
        ])->save();

        AuditLogger::record($old ? 'update' : 'create', $tpl, old: $old ?? [],
            new: $tpl->only(['subject', 'body', 'is_active']),
            module: 'security', pageKey: 'A1.8',
            reason: "Notification template {$key} configured");

        return back()->with('success', 'Template "'.$meta['label'].'" saved.');
    }

    /** Clearing a key back to built-in wording (void). */
    public function destroy(string $key): RedirectResponse
    {
        abort_unless(array_key_exists($key, NotificationTemplate::KEYS), 404);

        $tpl = NotificationTemplate::where('template_key', $key)->firstOrFail();
        $old = $tpl->only(['subject', 'body', 'is_active']);
        $tpl->delete();

        AuditLogger::record('void', $tpl, old: $old, module: 'security', pageKey: 'A1.8',
            reason: "Notification template {$key} reset to default");

        return back()->with('success', 'Template reset — the built-in wording now applies.');
    }

    public function export(Request $request): StreamedResponse
    {
        AuditLogger::record('export', null, new: ['rows' => count(NotificationTemplate::KEYS)],
            module: 'security', pageKey: 'A1.8', reason: 'Notification templates exported');

        return $this->streamCsv('notification-templates.csv', [
            ['template_key', 'label', 'channel', 'configured', 'active', 'subject', 'body'],
            ...$this->rows()->map(fn ($r) => [
                $r['template_key'], $r['label'], $r['channel'],
                $r['configured'] ? 'yes' : 'no', $r['is_active'] ? 'yes' : 'no',
                $r['subject'], $r['body'],
            ]),
        ]);
    }

    protected function rows()
    {
        $configured = NotificationTemplate::all()->keyBy('template_key');

        return collect(NotificationTemplate::KEYS)->map(fn ($meta, $key) => [
            'template_key' => $key,
            'label' => $meta['label'],
            'channel' => $meta['channel'],
            'has_subject' => $meta['subject'],
            'fields' => $meta['fields'],
            'configured' => $configured->has($key),
            'is_active' => $configured[$key]->is_active ?? true,
            'subject' => $configured[$key]->subject ?? null,
            'body' => $configured[$key]->body ?? null,
        ])->values();
    }
}
