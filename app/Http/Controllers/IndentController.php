<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\DepartmentIndent;
use App\Models\Drug;
use App\Models\Store;
use App\Services\IndentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** B10.8 — indent worklist + forms. Two lanes: indents FROM the
 *  actor's departments (dept side) and TO the actor's stores (the
 *  fulfilment queue). All rules live in IndentService (K-4). */
class IndentController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $deptIds = $user->departmentAccess()->pluck('departments.id');
        $storeIds = $user->assignedStores()->pluck('stores.id');
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        $indents = DepartmentIndent::with(['store:id,code,name', 'department:id,code,name',
            'items:id,department_indent_id,drug_id,qty_requested,qty_issued', 'createdBy:id,name'])
            ->where(fn ($q) => $q->whereIn('department_id', $deptIds)->orWhereIn('store_id', $storeIds))
            ->when($from, fn ($s) => $s->whereDate('created_at', '>=', $from))
            ->when($to, fn ($s) => $s->whereDate('created_at', '<=', $to))
            ->orderByDesc('id')->limit(200)->get()
            ->map(fn (DepartmentIndent $i) => [
                'id' => $i->id,
                'number' => $i->indent_number,
                'department' => $i->department?->name,
                'store' => $i->store?->name,
                'status' => $i->status,
                'lines' => $i->items->count(),
                'requested_qty' => (float) $i->items->sum('qty_requested'),
                'needed_by' => $i->needed_by?->toDateString(),
                'created_by' => $i->createdBy?->name,
                'created_at' => $i->created_at?->toDateTimeString(),
                'side' => $deptIds->contains($i->department_id) && ! $storeIds->contains($i->store_id)
                    ? 'dept' : 'store',
            ]);

        return Inertia::render('Indents/Index', [
            'indents' => $indents,
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }

    public function create(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Indents/Form', [
            'departments' => $user->departmentAccess()
                ->where('active', true)->orderBy('name')->get(['departments.id', 'code', 'name']),
            'stores' => Store::where('active', true)->orderBy('display_order')->orderBy('id')
                ->get(['id', 'code', 'name', 'store_type']),
            'drugs' => Drug::forBranch($user->branch_id)->where('active', true)
                ->with('dosageForm:id,name')->orderBy('name')->limit(500)->get()
                ->map(fn (Drug $d) => ['id' => $d->id, 'label' => $d->label()]),
        ]);
    }

    public function store(Request $request, IndentService $svc): RedirectResponse
    {
        $data = $request->validate([
            'department_id' => ['required', Rule::exists('departments', 'id')
                ->where('company_id', $request->user()->company_id)],
            'store_id' => ['required', Rule::exists('stores', 'id')
                ->where('company_id', $request->user()->company_id)],
            'needed_by' => 'nullable|date',
            'note' => 'nullable|string|max:500',
            'submit' => 'nullable|boolean',
            'items' => 'required|array|min:1',
            'items.*.drug_id' => ['required', Rule::exists('drugs', 'id')
                ->where('company_id', $request->user()->company_id)],
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.note' => 'nullable|string|max:300',
        ]);

        $indent = $svc->createIndent(
            Department::findOrFail($data['department_id']),
            Store::findOrFail($data['store_id']),
            $data['items'], $data['needed_by'] ?? null, $data['note'] ?? null,
            $request->user(), (bool) ($data['submit'] ?? false));

        return to_route('indents.index')
            ->with('success', "Indent {$indent->indent_number} ".($indent->status === 'submitted' ? 'submitted.' : 'drafted.'));
    }

    public function show(Request $request, DepartmentIndent $departmentIndent): Response
    {
        $user = $request->user();
        $departmentIndent->load(['store:id,code,name', 'department:id,code,name',
            'items.drug:id,name,strength,dosage_form_id', 'items.drug.dosageForm:id,name',
            'createdBy:id,name', 'approvedBy:id,name']);

        $isDept = $user->departmentAccess()->where('departments.id', $departmentIndent->department_id)->exists();
        $isStore = $departmentIndent->store->hasAssignedUser($user);
        abort_unless($isDept || $isStore, 404); // strict I-9 — uninvolved users don't read it

        return Inertia::render('Indents/Show', [
            'indent' => [
                'id' => $departmentIndent->id,
                'number' => $departmentIndent->indent_number,
                'status' => $departmentIndent->status,
                'department' => $departmentIndent->department?->name,
                'store' => $departmentIndent->store?->name,
                'needed_by' => $departmentIndent->needed_by?->toDateString(),
                'note' => $departmentIndent->note,
                'reject_reason' => $departmentIndent->reject_reason,
                'cancel_reason' => $departmentIndent->cancel_reason,
                'created_by' => $departmentIndent->createdBy?->name,
                'approved_by' => $departmentIndent->approvedBy?->name,
                'approved_at' => $departmentIndent->approved_at?->toDateTimeString(),
                'own_doc' => (int) $departmentIndent->created_by === (int) $user->id,
                'is_dept_side' => $isDept,
                'is_store_side' => $isStore,
                'created_at' => $departmentIndent->created_at?->toDateTimeString(),
            ],
            'items' => $departmentIndent->items->map(fn ($i) => [
                'id' => $i->id,
                'drug' => $i->drug?->label(),
                'controlled' => (bool) $i->drug?->controlled,
                'requested' => (float) $i->qty_requested,
                'issued' => (float) $i->qty_issued,
                'open' => $i->openQty(),
                'note' => $i->note,
            ]),
        ]);
    }

    public function submit(DepartmentIndent $departmentIndent, IndentService $svc): RedirectResponse
    {
        $t = $svc->submitIndent($departmentIndent, request()->user());

        return back()->with('success', "{$t->indent_number} submitted for approval.");
    }

    public function approve(DepartmentIndent $departmentIndent, IndentService $svc): RedirectResponse
    {
        $t = $svc->approveIndent($departmentIndent, request()->user());

        return back()->with('success', "{$t->indent_number} approved.");
    }

    public function reject(Request $request, DepartmentIndent $departmentIndent, IndentService $svc): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:300']);
        $t = $svc->rejectIndent($departmentIndent, $data['reason'], $request->user());

        return back()->with('success', "{$t->indent_number} rejected.");
    }

    public function issue(Request $request, DepartmentIndent $departmentIndent, IndentService $svc): RedirectResponse
    {
        $data = $request->validate([
            'items' => 'required|array',
            'items.*' => 'numeric|min:0',
        ]);

        $t = $svc->issueItems($departmentIndent, $data['items'], $request->user());

        return back()->with('success', "Issued against {$t->indent_number} — {$t->status}.");
    }

    public function close(Request $request, DepartmentIndent $departmentIndent, IndentService $svc): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:300']);
        $t = $svc->closeIndent($departmentIndent, $data['reason'], $request->user());

        return back()->with('success', "{$t->indent_number} closed (shortfall accepted).");
    }

    public function cancel(Request $request, DepartmentIndent $departmentIndent, IndentService $svc): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:300']);
        $t = $svc->cancelIndent($departmentIndent, $data['reason'], $request->user());

        return back()->with('success', "{$t->indent_number} cancelled.");
    }
}
