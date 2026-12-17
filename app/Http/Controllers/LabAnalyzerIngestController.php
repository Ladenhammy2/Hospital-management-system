<?php

namespace App\Http\Controllers;

use App\Models\IntegrationKey;
use App\Services\LabAnalyzerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** B6.10/A-10 — the analyzer ingest endpoint (V-13). The
 *  integration.key middleware has already authenticated the caller
 *  and set the tenant context; the analyzer identity comes from the
 *  KEY, never the payload — a key can only log as the instrument it
 *  was minted for (least privilege, defined mapping). The service
 *  sanitises and truncates every field. */
class LabAnalyzerIngestController extends Controller
{
    public function store(Request $request, LabAnalyzerService $service): JsonResponse
    {
        $data = $request->validate([
            'direction' => ['required', 'in:inbound,outbound'],
            'message_type' => ['nullable', 'string', 'max:40'],
            'external_ref' => ['nullable', 'string', 'max:80'],
            'summary' => ['required', 'string', 'max:300'],
            'payload' => ['nullable', 'string', 'max:65536'],
            'occurred_at' => ['nullable', 'date'],
        ]);

        /** @var IntegrationKey $key */
        $key = $request->attributes->get('integration_key');

        try {
            $message = $service->log($data + ['analyzer_name' => $key->name]);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'The frame was rejected.',
                'errors' => $e->errors(),
                'correlation_id' => (string) Str::uuid(),
            ], 422);
        }

        return response()->json([
            'id' => $message->id,
            'status' => $message->status,
            'correlation_id' => (string) Str::uuid(),
        ], 201);
    }
}
