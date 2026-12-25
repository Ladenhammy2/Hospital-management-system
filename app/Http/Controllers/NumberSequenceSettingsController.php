<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\StreamsCsv;
use App\Models\NumberSequence;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A1.9 — Number Sequence Settings. D-10/F-9: rows are created by
 *  first use and configured here — never created or deleted by hand.
 *  `next_number` moves forward only: a backward jump can re-issue a
 *  number already on a live document. The model is NOT tenant-scoped
 *  (it's called from CLI/jobs too) — every query here filters
 *  company_id explicitly (S-7). */
class NumberSequenceSettingsController extends Controller
{
    use StreamsCsv;

    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'security', pageKey: 'A1.9',
            reason: 'Number sequences viewed');

        return Inertia::render('Settings/NumberSequences', [
            'rows' => $this->rows($request->user()->company_id),
        ]);
    }

    public function update(Request $request, int $sequence): RedirectResponse
    {
        $seq = NumberSequence::where('company_id', $request->user()->company_id)
            ->findOrFail($sequence);

        $data = $request->validate([
            'prefix' => ['required', 'string', 'max:10', 'regex:/^[A-Za-z0-9\-_]+$/'],
            'pad_length' => ['required', 'integer', 'min:2', 'max:12'],
            'next_number' => ['required', 'integer', 'min:'.$seq->next_number],
        ], [
            'prefix.regex' => 'The prefix may only contain letters, numbers, dashes and underscores.',
            'next_number.min' => "The next number can only move forward (F-9) — it may not fall below {$seq->next_number}.",
        ]);

        $old = $seq->only(['prefix', 'next_number', 'pad_length']);
        $seq->update($data);

        AuditLogger::record('update', $seq, old: $old,
            new: $seq->only(['prefix', 'next_number', 'pad_length']),
            module: 'security', pageKey: 'A1.9',
            reason: "Sequence {$seq->document_type} reconfigured");

        return back()->with('success', "Sequence {$seq->document_type} updated — next issue: ".$this->preview($seq));
    }

    public function export(Request $request): StreamedResponse
    {
        AuditLogger::record('export', null, new: ['rows' => NumberSequence::where('company_id', $request->user()->company_id)->count()],
            module: 'security', pageKey: 'A1.9', reason: 'Number sequences exported');

        return $this->streamCsv('number-sequences.csv', [
            ['document_type', 'prefix', 'next_number', 'pad_length', 'next_issued'],
            ...$this->rows($request->user()->company_id)->map(
                fn ($r) => [$r['document_type'], $r['prefix'], $r['next_number'], $r['pad_length'], $r['next_issued']]),
        ]);
    }

    protected function rows(?int $companyId)
    {
        return NumberSequence::where('company_id', $companyId)
            ->orderBy('document_type')->get()
            ->map(fn (NumberSequence $s) => [
                'id' => $s->id,
                'document_type' => $s->document_type,
                'prefix' => $s->prefix,
                'next_number' => $s->next_number,
                'pad_length' => $s->pad_length,
                'next_issued' => $this->preview($s),
                'updated_at' => $s->updated_at?->toIso8601String(),
            ]);
    }

    private function preview(NumberSequence $s): string
    {
        return $s->prefix.str_pad((string) $s->next_number, $s->pad_length, '0', STR_PAD_LEFT);
    }
}
