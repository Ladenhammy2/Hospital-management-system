<?php

namespace App\Services\Concerns;

use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** Shared I-9 store scoping for store-filtered reports: the actor
 *  reports only on stores they're assigned to (store_user), and a
 *  filter id outside that set is refused (S-7) — never silently
 *  re-scoped. Membership uses Store::hasAssignedUser, the same check
 *  the stock write path enforces, so read and write scoping agree. */
trait ResolvesReportStores
{
    /** Stores the actor may report on (I-9): own assigned, active. */
    private function storesFor(User $actor): Collection
    {
        return $actor->assignedStores()->where('active', true)
            ->orderBy('display_order')->orderBy('id')->get();
    }

    /** Validate the store filter against the actor's access. A foreign
     *  or unassigned id throws (S-7); null means "all my stores". */
    private function resolveStore(User $actor, ?int $storeId): ?Store
    {
        if (! $storeId) {
            return null;
        }
        // Stores are company-scoped (no branch_id) — the company global
        // scope already hides foreign tenants; the explicit check is for
        // safety when a caller bypasses context.
        $store = Store::find($storeId);
        if (! $store || $store->company_id !== $actor->company_id) {
            throw ValidationException::withMessages(['store' => 'Unknown store.']);
        }
        if (! $store->hasAssignedUser($actor)) {
            throw ValidationException::withMessages([
                'store' => 'You are not assigned to this store (I-9).',
            ]);
        }

        return $store;
    }
}
