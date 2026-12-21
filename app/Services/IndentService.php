<?php

namespace App\Services;

use App\Models\Department;
use App\Models\DepartmentIndent;
use App\Models\DepartmentIndentItem;
use App\Models\Drug;
use App\Models\NumberSequence;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B10.8 — department indents: the internal pull. A department member
 *  asks a store for stock; a store member approves (Z-4, B10.8S
 *  override) then issues — each issue posts FEFO `issue` movements
 *  through the locked ledger (I-1/I-2/I-3 inherit), and controlled
 *  drugs land in the register via the postLocked hook (I-10).
 *
 *  Access split (strict I-9):
 *    dept side  — create / submit / cancel need department membership
 *    store side — approve / reject / issue / close need store access
 *
 *  All membership/SoD checks run BEFORE the transaction opens so the
 *  denied audit survives the rollback. Document lock → store lock. */
class IndentService
{
    public function __construct(protected PharmacyStockService $stock) {}

    // --------------------------------------------------------------
    // Dept side — raise + submit + cancel

    /** @param  array<int, array{drug_id:int, quantity:float}>  $items */
    public function createIndent(Department $dept, Store $store, array $items,
        ?string $neededBy, ?string $note, User $actor, bool $submit = false): DepartmentIndent
    {
        $this->assertDeptMember($dept, $actor, 'create');

        if (! $store->active) {
            throw ValidationException::withMessages(['store_id' => 'That store is inactive.']);
        }
        if (empty($items)) {
            throw ValidationException::withMessages(['items' => 'An indent needs at least one line.']);
        }
        foreach ($items as $l) {
            if ((float) ($l['quantity'] ?? 0) <= 0) {
                throw ValidationException::withMessages(['items' => 'Quantities must be positive.']);
            }
            if (! Drug::find($l['drug_id'] ?? 0)) {
                throw ValidationException::withMessages(['items' => 'Unknown drug on a line.']);
            }
        }

        return DB::transaction(function () use ($dept, $store, $items, $neededBy, $note, $actor, $submit) {
            $indent = DepartmentIndent::create([
                'indent_number' => NumberSequence::next($actor->company_id, 'IND'),
                'store_id' => $store->id,
                'department_id' => $dept->id,
                'needed_by' => $neededBy,
                'status' => $submit ? 'submitted' : 'draft',
                'note' => $note,
                'created_by' => $actor->id,
            ]);

            foreach ($items as $l) {
                DepartmentIndentItem::create([
                    'department_indent_id' => $indent->id,
                    'drug_id' => $l['drug_id'],
                    'qty_requested' => (float) $l['quantity'],
                    'note' => $l['note'] ?? null,
                ]);
            }

            AuditLogger::record('create', $indent, new: [
                'indent' => $indent->indent_number, 'store' => $store->code,
                'department' => $dept->code, 'lines' => count($items),
                'status' => $indent->status,
            ], module: 'procurement', pageKey: 'B10.8', reason: 'Indent raised');

            return $indent;
        });
    }

    /** draft → submitted — dept member only. */
    public function submitIndent(DepartmentIndent $indent, User $actor): DepartmentIndent
    {
        $indent->refresh();
        $this->assertDeptMember($indent->department, $actor, 'create');

        return $this->transition($indent, 'draft', 'submitted', $actor, 'Indent submitted');
    }

    /** draft|submitted → cancelled — dept member, mandatory reason. */
    public function cancelIndent(DepartmentIndent $indent, string $reason, User $actor): DepartmentIndent
    {
        $indent->refresh();
        $this->assertDeptMember($indent->department, $actor, 'void');

        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A cancel reason is required.']);
        }
        if (! in_array($indent->status, ['draft', 'submitted'], true)) {
            throw ValidationException::withMessages(['indent' => "Indent is {$indent->status} — only drafts and submitted indents cancel."]);
        }

        return DB::transaction(function () use ($indent, $reason, $actor) {
            $ind = DepartmentIndent::whereKey($indent->id)->lockForUpdate()->firstOrFail();
            if (! in_array($ind->status, ['draft', 'submitted'], true)) {
                throw ValidationException::withMessages(['indent' => "Indent is {$ind->status} — only drafts and submitted indents cancel."]);
            }
            $ind->forceFill([
                'status' => 'cancelled', 'cancelled_by' => $actor->id,
                'cancelled_at' => now(), 'cancel_reason' => $reason,
            ])->save();

            AuditLogger::record('void', $ind, old: ['status' => $indent->status], new: [
                'status' => 'cancelled', 'reason' => $reason,
            ], module: 'procurement', pageKey: 'B10.8', reason: "Cancelled {$ind->indent_number}");

            return $ind->fresh();
        });
    }

    // --------------------------------------------------------------
    // Store side — approve / reject / issue / close

    /** submitted → approved. Z-4: approver ≠ requester (B10.8S override). */
    public function approveIndent(DepartmentIndent $indent, User $actor): DepartmentIndent
    {
        $indent->refresh();
        $this->assertStoreMember($indent->store, $actor, 'approve');
        $self = $this->denyIfSelfApproval($indent->created_by, $actor, $indent,
            'You raised this indent — a different user must approve it (Z-4).', 'B10.8S');

        return DB::transaction(function () use ($indent, $actor, $self) {
            $ind = DepartmentIndent::whereKey($indent->id)->lockForUpdate()->firstOrFail();
            if ($ind->status !== 'submitted') {
                throw ValidationException::withMessages(['indent' => "Indent is {$ind->status} — only submitted indents approve."]);
            }
            $ind->forceFill([
                'status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now(),
            ])->save();

            AuditLogger::record('approve', $ind, old: ['status' => 'submitted'], new: [
                'status' => 'approved', 'approved_by' => $actor->name,
            ], module: 'procurement', pageKey: 'B10.8',
                reason: 'Indent approved'.($self ? ' (self — B10.8S override)' : ' (Z-4)'));

            return $ind->fresh();
        });
    }

    /** submitted → rejected — store member, Z-4, mandatory reason. */
    public function rejectIndent(DepartmentIndent $indent, string $reason, User $actor): DepartmentIndent
    {
        $indent->refresh();
        $this->assertStoreMember($indent->store, $actor, 'approve');
        $this->denyIfSelfApproval($indent->created_by, $actor, $indent,
            'You raised this indent — a different user must reject it (Z-4).', 'B10.8S');

        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A rejection reason is required.']);
        }

        return DB::transaction(function () use ($indent, $reason, $actor) {
            $ind = DepartmentIndent::whereKey($indent->id)->lockForUpdate()->firstOrFail();
            if ($ind->status !== 'submitted') {
                throw ValidationException::withMessages(['indent' => "Indent is {$ind->status} — only submitted indents reject."]);
            }
            $ind->forceFill(['status' => 'rejected', 'reject_reason' => $reason])->save();

            AuditLogger::record('void', $ind, old: ['status' => 'submitted'], new: [
                'status' => 'rejected', 'reason' => $reason,
            ], module: 'procurement', pageKey: 'B10.8', reason: "Rejected {$ind->indent_number}");

            return $ind->fresh();
        });
    }

    /** Issue stock against an approved/part-issued indent — FEFO
     *  `issue` movements post per line; rolls to issued|part_issued.
     *
     *  @param  array<int, float>  $qtys  item_id ⇒ qty to issue now */
    public function issueItems(DepartmentIndent $indent, array $qtys, User $actor): DepartmentIndent
    {
        $indent->refresh();
        $this->assertStoreMember($indent->store, $actor, 'edit');

        if (! $indent->isIssuable()) {
            throw ValidationException::withMessages(['indent' => "Indent is {$indent->status} — only approved indents issue."]);
        }

        return DB::transaction(function () use ($indent, $qtys, $actor) {
            $ind = DepartmentIndent::whereKey($indent->id)->lockForUpdate()->firstOrFail();
            if (! $ind->isIssuable()) {
                throw ValidationException::withMessages(['indent' => "Indent is {$ind->status} — only approved indents issue."]);
            }
            $store = Store::whereKey($ind->store_id)->lockForUpdate()->firstOrFail(); // V-9

            $any = false;
            foreach ($ind->items as $item) {
                $qty = (float) ($qtys[$item->id] ?? 0);
                if ($qty < 0) {
                    throw ValidationException::withMessages(['items' => 'Issue quantities cannot be negative.']);
                }
                if ($qty === 0.0) {
                    continue;
                }
                $open = (float) $item->qty_requested - (float) $item->qty_issued;
                if ($qty > $open + 0.0005) {
                    throw ValidationException::withMessages([
                        'items' => "Issuing {$qty} but only {$open} open on {$item->drug->name} — can't over-issue.",
                    ]);
                }

                // FEFO — may span batches; every pick posts an `issue`
                // movement provenanced back to this indent line.
                foreach ($this->stock->fefoPicks($store, $item->drug, $qty) as $pick) {
                    $this->stock->postLocked($store, $item->drug, 'issue', $pick['quantity'], $actor, [
                        'batch' => $pick['batch'],
                        'source_type' => 'indent_item', 'source_id' => $item->id,
                        'note' => "Indent {$ind->indent_number} → {$ind->department?->code}",
                    ]);
                }
                $item->forceFill(['qty_issued' => (float) $item->qty_issued + $qty])->save();
                $any = true;
            }

            if (! $any) {
                throw ValidationException::withMessages(['items' => 'Nothing to issue — enter at least one quantity.']);
            }

            $ind->refresh();
            $allFilled = $ind->items()->whereRaw('qty_issued + 0.0005 < qty_requested')->doesntExist();
            $ind->forceFill(['status' => $allFilled ? 'issued' : 'part_issued'])->save();

            AuditLogger::record('update', $ind, new: [
                'status' => $ind->status, 'issued_by' => $actor->name,
            ], module: 'procurement', pageKey: 'B10.8', reason: "Issued against {$ind->indent_number}");

            return $ind->fresh();
        });
    }

    /** approved|part_issued → closed — the dept accepts the shortfall
     *  and stops waiting; a reason is mandatory (U-2). */
    public function closeIndent(DepartmentIndent $indent, string $reason, User $actor): DepartmentIndent
    {
        $indent->refresh();
        $this->assertDeptMember($indent->department, $actor, 'edit');

        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A close reason is required.']);
        }
        if (! $indent->isIssuable()) {
            throw ValidationException::withMessages(['indent' => "Indent is {$indent->status} — nothing left to close."]);
        }

        return DB::transaction(function () use ($indent, $reason, $actor) {
            $ind = DepartmentIndent::whereKey($indent->id)->lockForUpdate()->firstOrFail();
            if (! $ind->isIssuable()) {
                throw ValidationException::withMessages(['indent' => "Indent is {$ind->status} — nothing left to close."]);
            }
            $ind->forceFill([
                'status' => 'closed', 'closed_by' => $actor->id,
                'closed_at' => now(), 'reject_reason' => 'closed: '.$reason,
            ])->save();

            AuditLogger::record('update', $ind, old: ['status' => $indent->status], new: [
                'status' => 'closed', 'reason' => $reason,
            ], module: 'procurement', pageKey: 'B10.8', reason: "Closed {$ind->indent_number} (shortfall accepted)");

            return $ind->fresh();
        });
    }

    // --------------------------------------------------------------
    // internals

    protected function transition(DepartmentIndent $indent, string $from, string $to,
        User $actor, string $reason): DepartmentIndent
    {
        return DB::transaction(function () use ($indent, $from, $to, $actor, $reason) {
            $ind = DepartmentIndent::whereKey($indent->id)->lockForUpdate()->firstOrFail();
            if ($ind->status !== $from) {
                throw ValidationException::withMessages(['indent' => "Indent is {$ind->status} — only {$from} indents can {$to}."]);
            }
            $ind->forceFill(['status' => $to])->save();

            AuditLogger::record('update', $ind, old: ['status' => $from], new: ['status' => $to],
                module: 'procurement', pageKey: 'B10.8', reason: $reason);

            return $ind->fresh();
        });
    }

    /** Dept-side membership (department_user pivot) — denied audit
     *  outside the caller's transaction. */
    protected function assertDeptMember(Department $dept, User $actor, string $capability): void
    {
        if ($actor->departmentAccess()->where('departments.id', $dept->id)->exists()) {
            return;
        }
        AuditLogger::record('denied', $dept, new: [
            'capability' => $capability, 'department' => $dept->code,
        ], module: 'procurement', pageKey: 'B10.8', user: $actor,
            reason: "User {$actor->name} is not a member of department {$dept->name}");
        throw ValidationException::withMessages([
            'department' => "You aren't a member of {$dept->name} — indents come from your own departments.",
        ]);
    }

    /** Store-side membership (store_user pivot) — denied audit outside
     *  the caller's transaction. */
    protected function assertStoreMember(Store $store, User $actor, string $capability): void
    {
        if ($store->hasAssignedUser($actor)) {
            return;
        }
        AuditLogger::record('denied', $store, new: [
            'capability' => $capability, 'store' => $store->code,
        ], module: 'procurement', pageKey: 'B10.8', user: $actor,
            reason: "User {$actor->name} is not assigned to store {$store->code} (I-9)");
        throw ValidationException::withMessages([
            'store' => 'You are not assigned to this store (I-9) — ask an administrator to grant access.',
        ]);
    }

    /** Z-4 — requester can't decide their own indent unless the role
     *  holds the {pageKey}S 'approve' override. Outside any tx so the
     *  denial audits. Returns whether the actor IS the requester. */
    protected function denyIfSelfApproval(?int $creatorId, User $actor, $record, string $message, string $overrideKey): bool
    {
        $self = (int) $creatorId === (int) $actor->id;
        if ($self && ! $actor->hasPermission($overrideKey, 'approve')) {
            AuditLogger::record('denied', $record, new: ['capability' => 'approve'],
                module: 'procurement', pageKey: 'B10.8', user: $actor, reason: $message);
            throw ValidationException::withMessages(['approval' => $message]);
        }

        return $self;
    }
}
