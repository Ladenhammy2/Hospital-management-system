<?php

namespace App\Services;

use App\Models\IntegrationKey;
use App\Models\LabAnalyzer;
use App\Models\LabAnalyzerMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B6.10 — the analyzer interface's write path (V-13): every frame a
 *  connected instrument sends or receives lands here as one log row.
 *  The integration endpoint that authenticates and calls this service
 *  is interface work (service accounts, A-10); the page reads the log.
 *  `status` is the mapping pipeline's read model: an inbound frame is
 *  `received` until it maps to a result (`mapped`) or fails (`error`);
 *  an outbound order frame is `sent`. */
class LabAnalyzerService
{
    /** Record one interface message — the only writer. */
    public function log(array $msg): LabAnalyzerMessage
    {
        foreach (['analyzer_name', 'direction', 'summary'] as $f) {
            if (empty($msg[$f])) {
                throw ValidationException::withMessages([$f => "Analyzer message needs {$f}."]);
            }
        }
        if (! in_array($msg['direction'], LabAnalyzerMessage::DIRECTIONS, true)) {
            throw ValidationException::withMessages(['direction' => 'Direction is inbound or outbound.']);
        }

        return DB::transaction(fn () => LabAnalyzerMessage::create([
            'analyzer_id' => $this->resolveAnalyzerId($msg),
            'analyzer_name' => mb_substr(trim((string) $msg['analyzer_name']), 0, 80),
            'direction' => $msg['direction'],
            'message_type' => isset($msg['message_type']) ? mb_substr(trim((string) $msg['message_type']), 0, 40) : null,
            'status' => in_array($msg['status'] ?? null, LabAnalyzerMessage::STATUSES, true)
                ? $msg['status'] : ($msg['direction'] === 'outbound' ? 'sent' : 'received'),
            'external_ref' => isset($msg['external_ref']) ? mb_substr((string) $msg['external_ref'], 0, 80) : null,
            'summary' => mb_substr(trim((string) $msg['summary']), 0, 300),
            'payload' => isset($msg['payload']) ? (string) $msg['payload'] : null,
            'error_detail' => isset($msg['error_detail']) ? mb_substr((string) $msg['error_detail'], 0, 500) : null,
            'lab_result_id' => $msg['lab_result_id'] ?? null,
            'integration_key_id' => $msg['integration_key_id'] ?? null,
            'occurred_at' => $msg['occurred_at'] ?? now(),
            'processed_at' => $msg['processed_at'] ?? null,
        ]));
    }

    /** A6.10 — which registry row a frame belongs to: the posted key's
     *  linked analyzer first, then a name match inside the key's
     *  own company/branch (the registry is branch-owned). The raw
     *  `analyzer_name` string still lands for forensics either way;
     *  an unresolvable frame logs null — the log shows the name it
     *  claimed. */
    protected function resolveAnalyzerId(array $msg): ?int
    {
        $keyId = $msg['integration_key_id'] ?? null;
        $name = mb_substr(trim((string) $msg['analyzer_name']), 0, 80);
        $key = $keyId ? IntegrationKey::withoutGlobalScopes()->find($keyId) : null;

        $scope = LabAnalyzer::withoutGlobalScopes();
        if ($key) {
            $scope->where('company_id', $key->company_id)
                ->where('branch_id', $key->branch_id);
            $byKey = (clone $scope)->where('integration_key_id', $key->id)->value('id');
            if ($byKey) {
                return $byKey;
            }
        }

        return (clone $scope)->where('name', $name)->value('id');
    }

    /** The frame mapped to a posted result — the happy ending of an
     *  inbound message's pipeline. */
    public function markMapped(LabAnalyzerMessage $message, int $resultId): void
    {
        $message->update([
            'status' => 'mapped',
            'lab_result_id' => $resultId,
            'processed_at' => now(),
        ]);
    }

    public function markError(LabAnalyzerMessage $message, string $detail): void
    {
        $message->update([
            'status' => 'error',
            'error_detail' => mb_substr(trim($detail), 0, 500),
            'processed_at' => now(),
        ]);
    }
}
