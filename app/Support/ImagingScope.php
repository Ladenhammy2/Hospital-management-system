<?php

namespace App\Support;

use App\Models\ImagingModality;
use App\Models\ImagingOrderItem;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Validation\ValidationException;

/** S-9 phase-2 — modality scoping for radiology (same shape as I-9's
 *  store assignment): once any `imaging_modality_user` row exists for
 *  the company, a radiology desk user acts only on studies of their
 *  assigned modalities. Unconfigured = unrestricted — documented
 *  phase-1 behaviour, never silently widened: the feature arms when
 *  the first assignment lands (A1.1 user edit).
 *  A record-wide (is_system) role is wider scope by design.
 *  Enforcement lives at the desk verbs (schedule/unschedule/perform);
 *  dictation/approval stay unscoped — a radiologist reads across
 *  modalities. */
class ImagingScope
{
    /** Is modality scoping armed for the current tenant? */
    public static function configured(): bool
    {
        return ImagingModality::whereHas('assignedUsers')->exists();
    }

    /** The modality ids this user may work on (empty = none). */
    public static function modalitiesFor(User $user): array
    {
        return $user->assignedModalities()->pluck('imaging_modalities.id')->all();
    }

    /** May the user run desk verbs (schedule/drop/perform) on this
     *  study? True when scoping is unconfigured, the user is
     *  record-wide, or the study's modality is assigned. */
    public static function mayDesk(User $user, ?ImagingOrderItem $item): bool
    {
        if (! static::configured()) {
            return true;
        }
        if ($user->allRoles()->contains(fn ($r) => $r->is_system)) {
            return true;
        }
        $modalityId = $item?->test?->imaging_modality_id;
        if ($modalityId === null) {
            return true;   // modality-less catalogue rows can't lock anyone out
        }

        return in_array($modalityId, static::modalitiesFor($user), true);
    }

    /** Assert + denied-audit — call OUTSIDE the transaction so the
     *  audit survives the rollback (same pattern as RestrictedLab). */
    public static function assertDesk(User $user, ImagingOrderItem $item, string $pageKey): void
    {
        if (static::mayDesk($user, $item)) {
            return;
        }

        AuditLogger::record('denied', $item,
            new: ['modality' => $item->test?->modality?->name, 'verb' => 'desk'],
            module: 'radiology', pageKey: $pageKey,
            reason: "Modality scope — {$user->name} is not assigned to this modality (S-9)");

        throw ValidationException::withMessages([
            'item' => 'You are not assigned to this modality — only your modalities are in scope.',
        ]);
    }
}
