<?php

namespace App\Support;

use App\Models\LabOrderItem;
use App\Models\LabSection;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** §3.2 phase-2 — lab-section scoping (same shape as ImagingScope's
 *  modality assignment and I-9's store assignment): once any
 *  `lab_section_user` row exists for the company, a bench user acts
 *  only on items whose test sits in an assigned section.
 *  Unconfigured = unrestricted — the feature arms when the first
 *  assignment lands (A1.1 user edit); is_system roles are wider
 *  scope by design. Enforcement lives at the bench verbs
 *  (collect/receive/enter/verify/amend); release/print and QC stay
 *  unscoped — a pathologist signs across sections. */
class LabScope
{
    /** Is section scoping armed for the current tenant? */
    public static function configured(): bool
    {
        return LabSection::whereHas('assignedUsers')->exists();
    }

    /** The section ids this user may work on (empty = none). */
    public static function sectionsFor(User $user): array
    {
        return $user->assignedLabSections()->pluck('lab_sections.id')->all();
    }

    /** May the user run a bench verb on this order item's section? */
    public static function mayDesk(User $user, ?LabOrderItem $item): bool
    {
        if (! static::configured()) {
            return true;
        }
        if ($user->allRoles()->contains(fn ($r) => $r->is_system)) {
            return true;
        }
        $sectionId = $item?->test?->lab_section_id;
        if ($sectionId === null) {
            return true;   // section-less catalogue rows can't lock anyone out
        }

        return in_array($sectionId, static::sectionsFor($user), true);
    }

    /** Assert one item + denied-audit — call OUTSIDE the transaction
     *  so the audit survives the rollback (same as RestrictedLab). */
    public static function assertDesk(User $user, LabOrderItem $item, string $pageKey): void
    {
        if (static::mayDesk($user, $item)) {
            return;
        }

        AuditLogger::record('denied', $item,
            new: ['section' => $item->test?->section?->name, 'verb' => 'bench'],
            module: 'laboratory', pageKey: $pageKey,
            reason: "Section scope — {$user->name} is not assigned to this lab section (§3.2)");

        throw ValidationException::withMessages([
            'item' => 'You are not assigned to this lab section — only your sections are in scope.',
        ]);
    }

    /** Assert every covered item — a collect draw spans several
     *  items; the whole pick refuses if any test sits outside the
     *  actor's sections (no silent partial draw). */
    public static function assertDeskItems(User $user, Collection $items, string $pageKey): void
    {
        foreach ($items as $item) {
            static::assertDesk($user, $item, $pageKey);
        }
    }
}
