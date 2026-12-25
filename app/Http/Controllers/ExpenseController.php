<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\JournalEntry;
use App\Models\NumberSequence;
use App\Models\PrintTemplate;
use App\Models\Supplier;
use App\Services\AuditLogger;
use App\Services\GlService;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** B12.4 — Operating and overhead expenses. Auto-posts GL vouchers,
 *  tracks voucher prints (F-9), and reverses GL on void with Z-4 checks. */
class ExpenseController extends Controller
{
    public function __construct(private readonly GlService $glService) {}

    /** GET /finance/expenses — expense vouchers register. */
    public function index(Request $request): Response
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;

        $from = $request->query('from', now()->startOfMonth()->toDateString());
        $to = $request->query('to', now()->toDateString());
        $status = $request->query('status');
        $category = $request->query('category_id');

        $query = Expense::query()
            ->where('company_id', $companyId)
            ->with(['category:id,code,name', 'createdBy:id,name', 'journalEntry:id,entry_number'])
            ->when($from, fn ($q) => $q->where('expense_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('expense_date', '<=', $to))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($category, fn ($q) => $q->where('expense_category_id', $category))
            ->orderByDesc('expense_date')
            ->orderByDesc('id');

        $expenses = $query->paginate(25)->withQueryString()->through(fn (Expense $e) => [
            'id' => $e->id,
            'expense_number' => $e->expense_number,
            'expense_date' => $e->expense_date?->toDateString(),
            'category' => $e->category?->name,
            'payee' => $e->payee,
            'description' => $e->description,
            'amount' => (float) $e->amount,
            'method' => $e->method,
            'status' => $e->status,
            'journal_entry_id' => $e->journal_entry_id,
            'journal_number' => $e->journalEntry?->entry_number,
            'created_by' => $e->createdBy?->name,
        ]);

        $categories = ExpenseCategory::query()
            ->where('company_id', $companyId)
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        $stats = [
            'total_amount' => (float) (clone $query)->where('status', 'posted')->sum('amount'),
            'posted_count' => (clone $query)->where('status', 'posted')->count(),
            'voided_count' => (clone $query)->where('status', 'voided')->count(),
        ];

        return Inertia::render('Finance/Expenses/Index', [
            'expenses' => $expenses,
            'categories' => $categories,
            'filters' => [
                'from' => $from,
                'to' => $to,
                'status' => $status,
                'category_id' => $category,
            ],
            'stats' => $stats,
        ]);
    }

    /** GET /finance/expenses/new — form for recording new expense. */
    public function create(): Response
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;

        $categories = ExpenseCategory::query()
            ->where('company_id', $companyId)
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name']);

        $bankAccounts = BankAccount::query()
            ->where('company_id', $companyId)
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'bank_name', 'account_number'])
            ->map(fn ($b) => [
                'id' => $b->id,
                'label' => "{$b->name} ({$b->bank_name} - {$b->account_number})",
            ]);

        $suppliers = Supplier::query()
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        return Inertia::render('Finance/Expenses/Form', [
            'categories' => $categories,
            'bankAccounts' => $bankAccounts,
            'suppliers' => $suppliers,
            'methods' => Expense::METHODS,
            'defaultDate' => now()->toDateString(),
            'currency' => config('clinic.currency', 'KES'),
        ]);
    }

    /** POST /finance/expenses — record and post expense voucher. */
    public function store(Request $request): RedirectResponse
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;
        $branchId = TenantContext::branchId() ?? Auth::user()->branch_id;

        $data = $request->validate([
            'expense_date' => 'required|date',
            'expense_category_id' => ['required', 'integer', Rule::exists('expense_categories', 'id')->where('company_id', $companyId)],
            'payee' => 'required|string|max:150',
            'description' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0.01',
            'method' => ['required', 'string', Rule::in(Expense::METHODS)],
            'bank_account_id' => ['nullable', 'integer', Rule::exists('bank_accounts', 'id')->where('company_id', $companyId)],
            'supplier_id' => ['nullable', 'integer', Rule::exists('suppliers', 'id')],
            'reference' => 'nullable|string|max:100',
        ]);

        if (in_array($data['method'], ['bank', 'cheque'], true) && empty($data['bank_account_id'])) {
            throw ValidationException::withMessages([
                'bank_account_id' => 'A bank account is required when paying via bank or cheque.',
            ]);
        }

        $actor = $request->user();

        $expense = DB::transaction(function () use ($data, $actor, $companyId, $branchId) {
            $num = NumberSequence::next($companyId, 'EXP', ['prefix' => 'EXP-', 'pad_length' => 6]);

            $exp = Expense::create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'expense_number' => $num,
                'expense_date' => $data['expense_date'],
                'expense_category_id' => $data['expense_category_id'],
                'payee' => $data['payee'],
                'description' => $data['description'],
                'amount' => $data['amount'],
                'method' => $data['method'],
                'bank_account_id' => $data['bank_account_id'] ?? null,
                'supplier_id' => $data['supplier_id'] ?? null,
                'reference' => $data['reference'] ?? null,
                'status' => 'posted',
                'created_by' => $actor->id,
            ]);

            $category = ExpenseCategory::with('glAccount')->findOrFail($exp->expense_category_id);
            $drAccount = $category->glAccount ?? $this->glService->resolveAccount($companyId, 'expense_general');

            if ($exp->method === 'on_credit') {
                $crAccount = $this->glService->resolveAccount($companyId, 'ap_suppliers');
            } elseif (in_array($exp->method, ['bank', 'cheque'], true)) {
                $crAccount = ($exp->bank_account_id && $exp->bankAccount?->gl_account_id)
                    ? $exp->bankAccount->glAccount
                    : $this->glService->resolveAccount($companyId, 'bank');
            } else {
                $crAccount = $this->glService->resolveAccount($companyId, 'cash');
            }

            $je = $this->glService->post([
                'entry_date' => $exp->expense_date->toDateString(),
                'memo' => "Expense {$exp->expense_number}: {$exp->description} ({$exp->payee})",
                'branch_id' => $branchId,
                'source' => $exp,
                'lines' => [
                    ['gl_account_id' => $drAccount->id, 'debit' => (float) $exp->amount, 'credit' => 0],
                    ['gl_account_id' => $crAccount->id, 'debit' => 0, 'credit' => (float) $exp->amount],
                ],
            ], $actor);

            $exp->forceFill(['journal_entry_id' => $je->id])->save();

            AuditLogger::record('create', $exp,
                new: [
                    'expense_number' => $exp->expense_number,
                    'amount' => (float) $exp->amount,
                    'payee' => $exp->payee,
                    'category' => $category->name,
                    'journal' => $je->entry_number,
                ],
                module: 'finance', pageKey: 'B12.4',
                reason: "Expense {$exp->expense_number} recorded"
            );

            return $exp;
        });

        return redirect()->route('finance.expenses.show', $expense)
            ->with('success', "Expense voucher {$expense->expense_number} recorded and posted.");
    }

    /** GET /finance/expenses/{expense} — voucher view. */
    public function show(Expense $expense): Response
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;
        abort_if($expense->company_id !== $companyId, 404); // S-7

        $expense->load([
            'category:id,code,name',
            'bankAccount:id,name,bank_name,account_number',
            'supplier:id,name',
            'journalEntry:id,entry_number',
            'createdBy:id,name',
            'voidedBy:id,name',
        ]);

        return Inertia::render('Finance/Expenses/Show', [
            'expense' => [
                'id' => $expense->id,
                'expense_number' => $expense->expense_number,
                'expense_date' => $expense->expense_date?->toDateString(),
                'category' => $expense->category?->name,
                'payee' => $expense->payee,
                'description' => $expense->description,
                'amount' => (float) $expense->amount,
                'method' => $expense->method,
                'bank_account' => $expense->bankAccount ? "{$expense->bankAccount->name} ({$expense->bankAccount->bank_name})" : null,
                'supplier' => $expense->supplier?->name,
                'reference' => $expense->reference,
                'status' => $expense->status,
                'voided_reason' => $expense->voided_reason,
                'voided_by' => $expense->voidedBy?->name,
                'voided_at' => $expense->voided_at?->toIso8601String(),
                'printed_count' => $expense->printed_count,
                'journal_id' => $expense->journal_entry_id,
                'journal_number' => $expense->journalEntry?->entry_number,
                'created_by' => $expense->createdBy?->name,
                'created_at' => $expense->created_at?->toIso8601String(),
                'is_creator' => (int) $expense->created_by === (int) Auth::id(),
            ],
            'currency' => config('clinic.currency', 'KES'),
        ]);
    }

    /** GET /finance/expenses/{expense}/print — printable payment voucher with F-9 copy tracking. */
    public function print(Expense $expense): Response
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;
        abort_if($expense->company_id !== $companyId, 404);

        $expense->increment('printed_count');

        $expense->load([
            'category:id,code,name',
            'bankAccount:id,name,bank_name,account_number',
            'supplier:id,name',
            'journalEntry:id,entry_number',
            'createdBy:id,name',
        ]);

        return Inertia::render('Finance/Expenses/Print', [
            'template' => PrintTemplate::forDoc('expense_voucher')?->toDoc(),
            'expense' => [
                'id' => $expense->id,
                'expense_number' => $expense->expense_number,
                'expense_date' => $expense->expense_date?->toDateString(),
                'category' => $expense->category?->name,
                'payee' => $expense->payee,
                'description' => $expense->description,
                'amount' => (float) $expense->amount,
                'method' => $expense->method,
                'bank_account' => $expense->bankAccount ? "{$expense->bankAccount->name} - {$expense->bankAccount->account_number}" : null,
                'supplier' => $expense->supplier?->name,
                'reference' => $expense->reference,
                'status' => $expense->status,
                'journal_number' => $expense->journalEntry?->entry_number,
                'printed_count' => $expense->printed_count,
                'is_copy' => $expense->printed_count > 1,
                'created_by' => $expense->createdBy?->name,
                'created_at' => $expense->created_at?->toIso8601String(),
            ],
            'currency' => config('clinic.currency', 'KES'),
        ]);
    }

    /** POST /finance/expenses/{expense}/void — void expense and reverse GL entry (F-1). */
    public function void(Expense $expense, Request $request): RedirectResponse
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;
        abort_if($expense->company_id !== $companyId, 404);

        $data = $request->validate([
            'reason' => 'required|string|max:300',
        ]);

        $actor = $request->user();

        // Z-4: Creator cannot void own expense voucher without override permission
        $isSelf = (int) $expense->created_by === (int) $actor->id;
        if ($isSelf && ! $actor->hasPermission('B12.4', 'approve')) {
            AuditLogger::record('denied', $expense,
                new: ['capability' => 'void', 'reason' => 'Self-void of own expense voucher (Z-4)'],
                module: 'finance', pageKey: 'B12.4', user: $actor
            );
            throw ValidationException::withMessages([
                'reason' => 'You recorded this expense voucher — a second user must void it (Z-4).',
            ]);
        }

        DB::transaction(function () use ($expense, $data, $actor) {
            $exp = Expense::whereKey($expense->id)->lockForUpdate()->firstOrFail();
            if ($exp->isVoided()) {
                throw ValidationException::withMessages(['expense' => 'Expense is already voided.']);
            }

            $exp->forceFill([
                'status' => 'voided',
                'voided_reason' => $data['reason'],
                'voided_by' => $actor->id,
                'voided_at' => now(),
            ])->save();

            if ($exp->journal_entry_id) {
                $je = JournalEntry::find($exp->journal_entry_id);
                if ($je && $je->isPosted() && ! $je->reversed_by_id) {
                    $this->glService->reverse($je, "Expense {$exp->expense_number} voided: {$data['reason']}", $actor);
                }
            }

            AuditLogger::record('void', $exp,
                old: ['status' => 'posted'],
                new: ['status' => 'voided', 'reason' => $data['reason']],
                module: 'finance', pageKey: 'B12.4',
                reason: "Expense {$exp->expense_number} voided: {$data['reason']}"
            );
        });

        return redirect()->route('finance.expenses.show', $expense)
            ->with('success', "Expense voucher {$expense->expense_number} voided and GL entry reversed.");
    }

    /** GET /finance/expenses-export — CSV export. */
    public function export(Request $request): StreamedResponse
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;

        $from = $request->query('from');
        $to = $request->query('to');
        $status = $request->query('status');

        $query = Expense::query()
            ->where('company_id', $companyId)
            ->with(['category:id,name', 'createdBy:id,name'])
            ->when($from, fn ($q) => $q->where('expense_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('expense_date', '<=', $to))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderBy('expense_date')
            ->orderBy('id');

        AuditLogger::record('export', null,
            new: ['module' => 'finance', 'from' => $from, 'to' => $to],
            module: 'finance', pageKey: 'B12.4', reason: 'Expenses CSV export'
        );

        $filename = 'expenses_'.now()->format('Ymd_His').'.csv';

        return response()->streamDownload(function () use ($query) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Expense Number', 'Date', 'Category', 'Payee', 'Description', 'Amount', 'Method', 'Reference', 'Status', 'Recorded By']);

            $query->chunk(200, function ($expenses) use ($handle) {
                foreach ($expenses as $e) {
                    fputcsv($handle, [
                        $e->expense_number,
                        $e->expense_date?->toDateString(),
                        $e->category?->name,
                        $e->payee,
                        $e->description,
                        (float) $e->amount,
                        $e->method,
                        $e->reference,
                        $e->status,
                        $e->createdBy?->name,
                    ]);
                }
            });

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
        ]);
    }
}
