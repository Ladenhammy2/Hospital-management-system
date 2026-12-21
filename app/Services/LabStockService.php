<?php

namespace App\Services;

use App\Models\LabReagent;
use App\Models\LabStockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B6.12 — the reagent movement ledger (I-1): balances are sums of
 *  movements, never stored. Receipts add stock (batch + expiry ride
 *  along, I-2); usage is pulled FEFO — earliest-expiring positive
 *  batch first — and can never oversell the balance (I-3, off by
 *  default) or draw from an expired batch; adjustments carry a
 *  mandatory reason (I-5). Every row is append-only and audited. */
class LabStockService
{
    /** Post one movement. `quantity` is always positive on input —
     *  the sign comes from the type. */
    public function move(LabReagent $reagent, array $data, User $actor, string $pageKey = 'B6.12'): LabStockMovement
    {
        $type = $data['type'] ?? null;
        if (! in_array($type, LabStockMovement::TYPES, true)) {
            throw ValidationException::withMessages(['type' => 'Movement is receipt, usage or adjustment.']);
        }

        $qty = (float) ($data['quantity'] ?? 0);
        if ($qty <= 0) {
            throw ValidationException::withMessages(['quantity' => 'Quantity must be positive — the type sets the direction.']);
        }

        $reason = trim((string) ($data['reason'] ?? ''));
        if ($type !== 'receipt' && $reason === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required on usage and adjustments (I-5).']);
        }

        return DB::transaction(function () use ($reagent, $type, $qty, $reason, $data, $actor, $pageKey) {
            // V-9 — serialize movements on the reagent row.
            $reagent = LabReagent::whereKey($reagent->id)->lockForUpdate()->firstOrFail();

            $batch = ! empty($data['batch_no']) ? trim((string) $data['batch_no']) : null;
            $expires = $data['expires_at'] ?? null;
            $signed = $qty;

            if ($type === 'usage') {
                $signed = -$qty;
                // I-3 — never take the balance negative.
                if ($reagent->balance() < $qty) {
                    throw ValidationException::withMessages([
                        'quantity' => "Only {$reagent->balance()} {$reagent->unit?->name} on hand — negative stock is off (I-3).",
                    ]);
                }
                // I-2 — FEFO: an explicit batch is checked (not expired,
                // enough on it); no batch means the earliest-expiring
                // stocked batch is drawn for them.
                if ($batch) {
                    $this->guardBatch($reagent, $batch, $qty);
                } else {
                    $batch = $this->fefoBatch($reagent, $qty);
                    if ($batch === null) {
                        throw ValidationException::withMessages([
                            'batch_no' => 'No unexpired batch holds that quantity — check the ledger.',
                        ]);
                    }
                }
            } elseif ($type === 'adjustment') {
                $signed = $qty * (($data['direction'] ?? 'out') === 'in' ? 1 : -1);
                if ($signed < 0 && $reagent->balance() < abs($signed)) {
                    throw ValidationException::withMessages([
                        'quantity' => "Only {$reagent->balance()} on hand — the adjustment would go negative (I-3).",
                    ]);
                }
            }

            $movement = $reagent->movements()->create([
                'type' => $type,
                'quantity' => $signed,
                'batch_no' => $batch,
                'expires_at' => $expires,
                'reason' => $reason !== '' ? $reason : null,
                'lab_order_item_id' => $data['lab_order_item_id'] ?? null,
            ]);

            AuditLogger::record('create', $movement,
                new: [
                    'reagent' => $reagent->name,
                    'type' => $type,
                    'quantity' => $signed,
                    'batch' => $batch,
                    'reason' => $movement->reason,
                    'by' => $actor->name,
                ],
                module: 'laboratory', pageKey: $pageKey,
                reason: "{$reagent->name}: {$type} {$signed}");

            return $movement;
        });
    }

    /** Per-batch balances — receipts and usage on the same batch_no
     *  net out; expired stock still counts on-hand (it must be
     *  adjusted out, not silently ignored). */
    public function batchBalances(LabReagent $reagent): array
    {
        return $reagent->movements()
            ->whereNotNull('batch_no')
            ->selectRaw('batch_no, MIN(expires_at) as expires_at, SUM(quantity) as qty')
            ->groupBy('batch_no')
            ->get()
            ->map(fn ($r) => [
                'batch_no' => $r->batch_no,
                'expires_at' => $r->expires_at,
                'qty' => (float) $r->qty,
            ])
            ->filter(fn ($b) => $b['qty'] > 0)
            ->sortBy('expires_at')
            ->values()
            ->all();
    }

    protected function guardBatch(LabReagent $reagent, string $batch, float $qty): void
    {
        $row = collect($this->batchBalances($reagent))->firstWhere('batch_no', $batch);
        if (! $row) {
            throw ValidationException::withMessages(['batch_no' => "Batch {$batch} has no stock."]);
        }
        if ($row['expires_at'] !== null && \Carbon\Carbon::parse($row['expires_at'])->isPast()) {
            throw ValidationException::withMessages([
                'batch_no' => "Batch {$batch} expired {$row['expires_at']} — it can't be issued (I-2).",
            ]);
        }
        if ($row['qty'] < $qty) {
            throw ValidationException::withMessages([
                'quantity' => "Batch {$batch} holds {$row['qty']} — not enough.",
            ]);
        }
    }

    /** Earliest-expiring batch holding at least $qty — FEFO (I-2). */
    protected function fefoBatch(LabReagent $reagent, float $qty): ?string
    {
        foreach ($this->batchBalances($reagent) as $row) {
            if ($row['expires_at'] !== null && \Carbon\Carbon::parse($row['expires_at'])->isPast()) {
                continue;
            }
            if ($row['qty'] >= $qty) {
                return $row['batch_no'];
            }
        }

        return null;
    }
}
