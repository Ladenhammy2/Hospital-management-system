<?php

namespace App\Http\Controllers;

use App\Models\CostCenter;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Services\AuditLogger;
use App\Services\GlService;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** B12.1 — General Ledger journal entries: manual vouchers, automated
 *  operational entries, draft/post lifecycle, and immutable reversal (F-1). */
class JournalEntryController extends Controller
{
    public function __construct(private readonly GlService $glService) {}

    /** GET /finance/journals — register of all journal vouchers. */
    public function index(Request $request): Response
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;

        $from = $request->query('from', now()->startOfMonth()->toDateString());
        $to = $request->query('to', now()->toDateString());
        $status = $request->query('status');

        $query = JournalEntry::query()
            ->where('company_id', $companyId)
            ->with(['postedBy:id,name', 'createdBy:id,name', 'lines'])
            ->when($from, fn ($q) => $q->where('entry_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('entry_date', '<=', $to))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderByDesc('entry_date')
            ->orderByDesc('id');

        $entries = $query->paginate(25)->withQueryString()->through(fn (JournalEntry $j) => [
            'id' => $j->id,
            'entry_number' => $j->entry_number,
            'entry_date' => $j->entry_date?->toDateString(),
            'memo' => $j->memo,
            'status' => $j->status,
            'source_type' => $j->source_type ? class_basename($j->source_type) : null,
            'source_id' => $j->source_id,
            'reverses_id' => $j->reverses_id,
            'reversed_by_id' => $j->reversed_by_id,
            'total_debit' => $j->totalDebit(),
            'total_credit' => $j->totalCredit(),
            'posted_by' => $j->postedBy?->name,
            'created_by' => $j->createdBy?->name,
        ]);

        $stats = [
            'total_posted' => JournalEntry::where('company_id', $companyId)->where('status', 'posted')->count(),
            'total_draft' => JournalEntry::where('company_id', $companyId)->where('status', 'draft')->count(),
            'period_entries' => (clone $query)->count(),
        ];

        return Inertia::render('Finance/Journals/Index', [
            'entries' => $entries,
            'filters' => [
                'from' => $from,
                'to' => $to,
                'status' => $status,
            ],
            'stats' => $stats,
        ]);
    }

    /** GET /finance/journals/create — new manual journal voucher form. */
    public function create(): Response
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;

        $accounts = GlAccount::query()
            ->where('company_id', $companyId)
            ->where('active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'type'])
            ->map(fn ($a) => [
                'id' => $a->id,
                'code' => $a->code,
                'name' => $a->name,
                'label' => "{$a->code} - {$a->name} (".ucfirst($a->type).")",
                'type' => $a->type,
            ]);

        $costCenters = CostCenter::query()
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name'])
            ->map(fn ($c) => [
                'id' => $c->id,
                'label' => $c->code ? "{$c->code} - {$c->name}" : $c->name,
            ]);

        return Inertia::render('Finance/Journals/Form', [
            'glAccounts' => $accounts,
            'costCenters' => $costCenters,
            'defaultDate' => now()->toDateString(),
            'currency' => config('clinic.currency', 'KES'),
        ]);
    }

    /** POST /finance/journals — store manual voucher. */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'entry_date' => 'required|date',
            'memo' => 'required|string|max:255',
            'is_draft' => 'nullable|boolean',
            'lines' => 'required|array|min:2',
            'lines.*.gl_account_id' => 'required|integer|exists:gl_accounts,id',
            'lines.*.cost_center_id' => 'nullable|integer|exists:cost_centers,id',
            'lines.*.debit' => 'nullable|numeric|min:0',
            'lines.*.credit' => 'nullable|numeric|min:0',
            'lines.*.memo' => 'nullable|string|max:255',
        ]);

        $isDraft = $request->boolean('is_draft');
        $entry = $this->glService->post($data, $request->user(), $isDraft);

        $verb = $isDraft ? 'saved as draft' : 'posted';

        return redirect()->route('finance.journals.show', $entry)
            ->with('success', "Journal voucher {$entry->entry_number} {$verb}.");
    }

    /** GET /finance/journals/{journal} — voucher details and lines. */
    public function show(JournalEntry $journal): Response
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;
        abort_if($journal->company_id !== $companyId, 404); // S-7

        $journal->load([
            'lines.glAccount:id,code,name,type',
            'lines.costCenter:id,code,name',
            'postedBy:id,name',
            'createdBy:id,name',
            'reverses:id,entry_number',
            'reversedBy:id,entry_number',
            'fiscalPeriod:id,code,name,status',
        ]);

        return Inertia::render('Finance/Journals/Show', [
            'entry' => [
                'id' => $journal->id,
                'entry_number' => $journal->entry_number,
                'entry_date' => $journal->entry_date?->toDateString(),
                'memo' => $journal->memo,
                'status' => $journal->status,
                'source_type' => $journal->source_type ? class_basename($journal->source_type) : null,
                'source_id' => $journal->source_id,
                'reverses' => $journal->reverses ? ['id' => $journal->reverses->id, 'number' => $journal->reverses->entry_number] : null,
                'reversed_by' => $journal->reversedBy ? ['id' => $journal->reversedBy->id, 'number' => $journal->reversedBy->entry_number] : null,
                'fiscal_period' => $journal->fiscalPeriod?->name,
                'currency' => $journal->currency,
                'exchange_rate' => $journal->exchange_rate,
                'posted_by' => $journal->postedBy?->name,
                'posted_at' => $journal->posted_at?->toIso8601String(),
                'created_by' => $journal->createdBy?->name,
                'created_at' => $journal->created_at?->toIso8601String(),
                'can_reverse' => $journal->isPosted() && ! $journal->reversed_by_id,
                'is_creator' => (int) $journal->posted_by === (int) Auth::id(),
            ],
            'lines' => $journal->lines->map(fn ($l) => [
                'id' => $l->id,
                'account_code' => $l->glAccount?->code,
                'account_name' => $l->glAccount?->name,
                'account_type' => ucfirst($l->glAccount?->type ?? ''),
                'cost_center' => $l->costCenter?->name,
                'debit' => (float) $l->debit,
                'credit' => (float) $l->credit,
                'memo' => $l->memo,
            ]),
            'totals' => [
                'debit' => $journal->totalDebit(),
                'credit' => $journal->totalCredit(),
            ],
        ]);
    }

    /** POST /finance/journals/{journal}/post — post a saved draft voucher. */
    public function postDraft(JournalEntry $journal, Request $request): RedirectResponse
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;
        abort_if($journal->company_id !== $companyId, 404);

        $entry = $this->glService->postDraft($journal, $request->user());

        return redirect()->route('finance.journals.show', $entry)
            ->with('success', "Journal voucher {$entry->entry_number} posted successfully.");
    }

    /** POST /finance/journals/{journal}/reverse — reverse an immutable voucher (F-1). */
    public function reverse(JournalEntry $journal, Request $request): RedirectResponse
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;
        abort_if($journal->company_id !== $companyId, 404);

        $data = $request->validate([
            'reason' => 'required|string|max:500',
        ]);

        $actor = $request->user();

        // Z-4 separation of duties: poster cannot reverse own entry without supervisor override
        $isSelf = (int) $journal->posted_by === (int) $actor->id;
        if ($isSelf && ! $actor->hasPermission('B12.1', 'approve')) {
            AuditLogger::record('denied', $journal,
                new: ['capability' => 'void', 'reason' => 'Self-reversal of own journal voucher (Z-4)'],
                module: 'finance', pageKey: 'B12.1', user: $actor
            );
            throw ValidationException::withMessages([
                'reason' => 'You posted this journal voucher — a second user must reverse it (Z-4).',
            ]);
        }

        $reversal = $this->glService->reverse($journal, $data['reason'], $actor);

        return redirect()->route('finance.journals.show', $reversal)
            ->with('success', "Journal {$journal->entry_number} reversed by {$reversal->entry_number}.");
    }

    /** GET /finance/journals-export — streamed CSV of journal vouchers. */
    public function export(Request $request): StreamedResponse
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;

        $from = $request->query('from');
        $to = $request->query('to');
        $status = $request->query('status');

        $query = JournalEntry::query()
            ->where('company_id', $companyId)
            ->with(['lines.glAccount', 'postedBy:id,name'])
            ->when($from, fn ($q) => $q->where('entry_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('entry_date', '<=', $to))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderBy('entry_date')
            ->orderBy('id');

        AuditLogger::record('export', null,
            new: ['module' => 'finance', 'from' => $from, 'to' => $to],
            module: 'finance', pageKey: 'B12.1', reason: 'Journal entries CSV export'
        );

        $filename = 'journal_entries_'.now()->format('Ymd_His').'.csv';

        return response()->streamDownload(function () use ($query) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Entry Number', 'Date', 'Status', 'Memo', 'Account Code', 'Account Name', 'Debit', 'Credit', 'Line Memo', 'Posted By']);

            $query->chunk(200, function ($entries) use ($handle) {
                foreach ($entries as $entry) {
                    foreach ($entry->lines as $line) {
                        fputcsv($handle, [
                            $entry->entry_number,
                            $entry->entry_date?->toDateString(),
                            $entry->status,
                            $entry->memo,
                            $line->glAccount?->code,
                            $line->glAccount?->name,
                            $line->debit > 0 ? (float) $line->debit : '',
                            $line->credit > 0 ? (float) $line->credit : '',
                            $line->memo,
                            $entry->postedBy?->name,
                        ]);
                    }
                }
            });

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
        ]);
    }
}
