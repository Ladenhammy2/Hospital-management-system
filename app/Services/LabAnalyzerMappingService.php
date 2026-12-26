<?php

namespace App\Services;

use App\Models\AnalyzerTestMapping;
use App\Models\IntegrationKey;
use App\Models\LabAnalyzer;
use App\Models\LabAnalyzerMessage;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabSample;
use App\Models\LabTestParameter;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** B6.10 — the frame→result mapping pipeline (V-13's second half).
 *
 *  An inbound message logged `received` is parsed by dialect, its
 *  accession resolved to a lab_sample, and each covered order item
 *  fed the observations matching its parameters — the write goes
 *  through LabResultService::enter, so C-4 flagging, critical alerts,
 *  S-9 and the preliminary → verify chain all apply unchanged (a
 *  machine result still needs a human second signature).
 *
 *  Dialects (per-instrument frame shapes):
 *   - `hl7`  — HL7v2-style pipe segments: OBR carries the specimen
 *              (accession = OBR-3, fallback OBR-2), OBX carries one
 *              observation (code = OBX-3 first component, value =
 *              OBX-5, unit = OBX-6). Multiple OBR groups are followed.
 *   - `csv`  — flat comma/semicolon lines "accession,code,value[,unit]"
 *              (a leading header row is skipped).
 *
 *  Analyte codes resolve per parameter: `analyzer_code` when set,
 *  else the parameter's own `code` (case-insensitive).
 *
 *  The write actor is a locked service-account user provisioned per
 *  integration key (entered_by is NOT NULL in lab_results): it holds
 *  a least-privilege "Lab Analyzer" role — B6.5 enter caps (which also
 *  satisfy S-9's bench care-relationship while the line is pending)
 *  plus B6.R so a restricted test's result can land from the
 *  instrument that produced it. It can never log in (status locked).
 */
class LabAnalyzerMappingService
{
    public const ROLE_NAME = 'Lab Analyzer';

    public function __construct(
        protected LabAnalyzerService $analyzer,
        protected LabResultService $results,
    ) {}

    /** Map one inbound `received`|`error` frame to results. Returns
     *  the (possibly re-stamped) message — `mapped` with the first
     *  result id linked, or `error` with the reason. Idempotent-safe:
     *  a reprocess on an already-entered draft rewrites the machine's
     *  own preliminary version (record ownership in enter()). */
    public function mapInbound(LabAnalyzerMessage $message, ?IntegrationKey $key = null): LabAnalyzerMessage
    {
        $key ??= $message->integration_key_id
            ? IntegrationKey::find($message->integration_key_id)
            : null;

        if ($message->direction !== 'inbound' || ! in_array($message->status, ['received', 'error'], true)) {
            return $message;
        }
        if (trim((string) $message->payload) === '') {
            return $message;   // log-only frame — nothing to map
        }
        if (! $key) {
            return $this->fail($message, 'Mapping needs the integration key that posted the frame.');
        }

        $actor = $this->machineUser($key);

        // — parse —
        try {
            $groups = $this->parse((string) $message->payload);
        } catch (ValidationException $e) {
            return $this->fail($message, 'Unparseable frame: '.collect($e->errors())->flatten()->first(), $actor);
        }

        // external_ref is the accession when the frame carries none.
        foreach ($groups as &$g) {
            $g['accession'] = $g['accession'] ?: $message->external_ref;
        }
        unset($g);
        $groups = array_values(array_filter($groups, fn ($g) => $g['accession'] || $g['observations']));
        if (! $groups) {
            return $this->fail($message, 'No accession or observations found in the frame.', $actor);
        }

        // A frame without observations (ack, order echo, header-only)
        // is a log row, not a result — it stays `received`.
        if (! collect($groups)->sum(fn ($g) => count($g['observations']))) {
            return $message;
        }

        $resultIds = [];
        $notes = [];
        $mappedCount = 0;

        foreach ($groups as $group) {
            $acc = $group['accession'];
            if (! $acc) {
                $notes[] = 'observation group without accession skipped';
                continue;
            }
            $sample = LabSample::where('accession_number', $acc)->first();
            if (! $sample) {
                $notes[] = "accession {$acc}: unknown sample";
                continue;
            }
            if ($sample->isRejected()) {
                $notes[] = "accession {$acc}: sample was rejected";
                continue;
            }

            // The tube may cover several order items — each takes the
            // observations matching ITS parameters.
            $items = $sample->items()
                ->whereIn('lab_order_items.status', ['received', 'resulted'])
                ->with('test.parameters')->get();
            if ($items->isEmpty()) {
                $notes[] = "accession {$acc}: no order item awaiting a result";
                continue;
            }

            foreach ($items as $item) {
                $values = $this->valuesFor($item, $group['observations'], $message->analyzer_id);
                if ($values === []) {
                    continue;
                }
                try {
                    $result = $this->results->enter(
                        $item, $values,
                        "Entered by analyzer {$message->analyzer_name}".($message->external_ref ? " (frame {$message->external_ref})" : ''),
                        $actor, 'B6.10');
                    $resultIds[] = $result->id;
                    $mappedCount += count($values);
                } catch (ValidationException $e) {
                    $notes[] = "item #{$item->id}: ".collect($e->errors())->flatten()->first();
                }
            }
        }

        if (! $resultIds) {
            return $this->fail($message, 'No value could be entered'.($notes ? ' — '.implode('; ', $notes) : '.'), $actor);
        }

        $this->analyzer->markMapped($message, $resultIds[0]);
        AuditLogger::record('update', $message,
            old: ['status' => 'received'],
            new: ['status' => 'mapped', 'results' => $resultIds, 'values' => $mappedCount],
            module: 'laboratory', pageKey: 'B6.10',
            reason: "Frame mapped → ".count($resultIds).' result(s)'
                .($notes ? ' — partial: '.implode('; ', $notes) : ''),
            user: $actor);

        return $message->fresh();
    }

    /** Outbound order frame — a per-instrument order dispatch: builds
     *  an HL7 ORM-style frame covering the order's open items and logs
     *  it `sent` (V-13 outbound direction, audited B6.10). */
    public function dispatchOrder(LabOrder $order, string $analyzerName, User $actor): LabAnalyzerMessage
    {
        $analyzerName = trim($analyzerName);
        if ($analyzerName === '') {
            throw ValidationException::withMessages(['analyzer_name' => 'Pick the target analyzer.']);
        }
        $items = $order->items()->with('test')->get()
            ->filter(fn (LabOrderItem $i) => ! in_array($i->status, ['cancelled'], true));
        if ($items->isEmpty()) {
            throw ValidationException::withMessages(['order' => 'No open test line on this order.']);
        }

        // Accessions per item when a draw exists — the instrument links
        // the work order to the tube it will see.
        $lines = ["MSH|^~\\&|CLINIC-HMS|||{$analyzerName}|".now()->format('YmdHis').'||ORM^O01|'.Str::uuid().'|P|2.5'];
        $setId = 0;
        foreach ($items as $item) {
            $setId++;
            $acc = $item->latestSample()?->accession_number ?? '';
            $code = $item->test?->code ?? '';
            $lines[] = "OBR|{$setId}||{$acc}|{$code}^{$item->test?->name}";
        }
        $frame = implode("\r\n", $lines);

        $message = $this->analyzer->log([
            // A6.10 — the registry row wins when the name resolves;
            // `log` also resolves it independently for inbound paths.
            'analyzer_id' => LabAnalyzer::where('name', $analyzerName)->value('id'),
            'analyzer_name' => $analyzerName,
            'direction' => 'outbound',
            'message_type' => 'ORM^O01',
            'status' => 'sent',
            'summary' => "Order dispatch — {$items->count()} test(s) on order #{$order->id}",
            'payload' => $frame,
            'occurred_at' => now(),
            'processed_at' => now(),
        ]);

        AuditLogger::record('create', $message,
            new: ['order' => $order->id, 'analyzer' => $analyzerName, 'items' => $items->count()],
            module: 'laboratory', pageKey: 'B6.10',
            reason: "Order #{$order->id} dispatched to {$analyzerName}",
            user: $actor);

        return $message;
    }

    /** Re-run mapping on a `received`|`error` message (operator action
     *  from the log page — e.g. after registering a missing analyte
     *  alias or receiving the sample late). */
    public function reprocess(LabAnalyzerMessage $message, User $actor): LabAnalyzerMessage
    {
        if ($message->direction !== 'inbound' || ! in_array($message->status, ['received', 'error'], true)) {
            throw ValidationException::withMessages([
                'message' => "This frame is {$message->status} — only received or error frames can be reprocessed.",
            ]);
        }
        $before = $message->status;
        $message = $this->mapInbound($message);

        AuditLogger::record('update', $message,
            old: ['status' => $before], new: ['status' => $message->status],
            module: 'laboratory', pageKey: 'B6.10',
            reason: "Reprocessed by {$actor->name}",
            user: $actor);

        return $message;
    }

    // ---------------- parsing ----------------

    /** @return array<int, array{accession: ?string, observations: array<int, array{code: string, value: string, unit: ?string, flag: ?string}>}> */
    protected function parse(string $payload): array
    {
        $lines = collect(preg_split('/\r\n|\r|\n/', trim($payload)))
            ->map(fn ($l) => trim($l))->filter()->values();
        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['payload' => 'The frame is empty.']);
        }

        return str_starts_with($lines->first(), 'MSH|')
            ? $this->parseHl7($lines->all())
            : $this->parseCsv($lines->all());
    }

    /** HL7v2-style: OBR opens an accession group, OBX appends an
     *  observation to the current one. */
    protected function parseHl7(array $lines): array
    {
        $groups = [];
        $current = null;

        foreach ($lines as $line) {
            $f = explode('|', $line);
            switch ($f[0]) {
                case 'OBR':
                    if ($current) {
                        $groups[] = $current;
                    }
                    // OBR-3 = filler/accession, OBR-2 = placer fallback.
                    $current = [
                        'accession' => trim($f[3] ?? '') ?: (trim($f[2] ?? '') ?: null),
                        'observations' => [],
                    ];
                    break;
                case 'OBX':
                    $current ??= ['accession' => null, 'observations' => []];
                    $code = strtoupper(trim(explode('^', (string) ($f[3] ?? ''))[0]));
                    $value = trim((string) ($f[5] ?? ''));
                    if ($code === '' || $value === '') {
                        break;   // malformed observation — skip, don't kill the frame
                    }
                    $current['observations'][] = [
                        'code' => $code,
                        'value' => $value,
                        'unit' => trim((string) ($f[6] ?? '')) ?: null,
                        'flag' => trim((string) ($f[8] ?? '')) ?: null,
                    ];
                    break;
            }
        }
        if ($current) {
            $groups[] = $current;
        }
        if (! $groups) {
            throw ValidationException::withMessages(['payload' => 'No OBR/OBX segments in the HL7 frame.']);
        }

        return $groups;
    }

    /** Flat rows "accession,code,value[,unit][,flag]" — comma or
     *  semicolon; a leading header row is skipped. */
    protected function parseCsv(array $lines): array
    {
        $groups = [];
        foreach ($lines as $i => $line) {
            $f = str_contains($line, ';') ? explode(';', $line) : explode(',', $line);
            $f = array_map('trim', $f);
            if ($i === 0 && strcasecmp($f[0] ?? '', 'accession') === 0) {
                continue;   // header row
            }
            if (count($f) < 3 || $f[0] === '' || $f[1] === '' || $f[2] === '') {
                continue;
            }
            $acc = $f[0];
            $groups[$acc] ??= ['accession' => $acc, 'observations' => []];
            $groups[$acc]['observations'][] = [
                'code' => strtoupper($f[1]),
                'value' => $f[2],
                'unit' => $f[3] ?? null,
                'flag' => $f[4] ?? null,
            ];
        }
        if (! $groups) {
            throw ValidationException::withMessages(['payload' => 'No "accession,code,value" rows in the frame.']);
        }

        return array_values($groups);
    }

    // ---------------- resolution ----------------

    /** Match observations to one order item's parameters — the frame
     *  code resolves registry-first (A6.11: the analyzer's own analyte
     *  code for the parameter), then the parameter's global
     *  `analyzer_code`, then the parameter `code`. */
    protected function valuesFor(LabOrderItem $item, array $observations, ?int $analyzerId = null): array
    {
        $byCode = $item->test?->parameters
            ->mapWithKeys(function (LabTestParameter $p) {
                $keys = [strtoupper((string) $p->code) => $p->id];
                if ($p->analyzer_code) {
                    $keys[strtoupper($p->analyzer_code)] = $p->id;
                }
                return $keys;
            }) ?? collect();

        // A6.11 — the registry mapping wins over the global fallback:
        // two machines may name the same analyte differently.
        if ($analyzerId) {
            $mapped = AnalyzerTestMapping::where('lab_analyzer_id', $analyzerId)
                ->whereIn('lab_test_parameter_id', $byCode->values())
                ->get(['lab_test_parameter_id', 'analyte_code']);
            foreach ($mapped as $m) {
                $byCode[strtoupper(trim($m->analyte_code))] = $m->lab_test_parameter_id;
            }
        }

        $values = [];
        foreach ($observations as $obs) {
            $paramId = $byCode->get($obs['code']);
            if ($paramId !== null) {
                $values[] = ['parameter_id' => $paramId, 'value' => $obs['value']];
            }
        }

        return $values;
    }

    protected function fail(LabAnalyzerMessage $message, string $detail, ?User $actor = null): LabAnalyzerMessage
    {
        $this->analyzer->markError($message, $detail);
        AuditLogger::record('update', $message,
            old: ['status' => 'received'], new: ['status' => 'error'],
            module: 'laboratory', pageKey: 'B6.10',
            reason: "Frame mapping failed — {$detail}",
            user: $actor);

        return $message->fresh();
    }

    /** The machine service-account for one integration key: a locked
     *  user holding the least-privilege analyzer role (B6.5 enter caps
     *  — which satisfy S-9's bench care-relationship — plus B6.R so the
     *  instrument can post restricted results it produced). */
    protected function machineUser(IntegrationKey $key): User
    {
        // company_id is outside Role's Fillable — forceFill it.
        $role = Role::withoutGlobalScopes()
            ->where('name', self::ROLE_NAME)->where('company_id', $key->company_id)->first();
        if (! $role) {
            $role = new Role;
            $role->forceFill([
                'name' => self::ROLE_NAME, 'company_id' => $key->company_id,
                'data_scope' => 'facility', 'is_system' => false, 'active' => true,
            ]);
            $role->save();
        }

        foreach ([
            'B6.5' => ['view', 'create', 'edit'],
            'B6.R' => ['view'],
            'B6.10' => ['view'],
        ] as $pageKey => $caps) {
            RolePermission::firstOrCreate(
                ['role_id' => $role->id, 'page_key' => $pageKey],
                collect(RolePermission::CAPABILITIES)
                    ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all());
        }

        $user = User::withoutGlobalScopes()->firstOrCreate(
            ['email' => "analyzer.{$key->id}@analyzer.invalid"],
            ['name' => "Analyzer {$key->name}", 'password' => bcrypt(Str::random(48))]);
        $user->forceFill([
            'company_id' => $key->company_id,
            'branch_id' => $key->branch_id,
            'status' => 'locked',          // a machine credential — never logs in
            'primary_role_id' => $role->id,
            'username' => "analyzer_{$key->id}",
        ])->save();

        return $user;
    }
}
