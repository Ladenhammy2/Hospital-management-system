<?php

namespace App\Http\Controllers;

use App\Models\ImagingOrderItem;
use App\Models\IntegrationKey;
use App\Services\ImagingReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** B7.4's PACS half — the V-13 machine endpoint a PACS node calls to
 *  link a study to an order line. The `pacs`-scope key authenticates
 *  and pins company+branch (defined mapping — an item outside the
 *  key's tenant resolves to a generic 404, never an oracle). */
class ImagingPacsController extends Controller
{
    public function store(Request $request, ImagingReportService $service): JsonResponse
    {
        $data = $request->validate([
            'imaging_order_item_id' => ['required', 'integer'],
            'study_uid' => ['required', 'string', 'max:128'],
            'url' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var IntegrationKey $key */
        $key = $request->attributes->get('integration_key');

        // Tenant scopes (set by the middleware from the key) do the
        // resolution — a foreign item is a 404, not an oracle leak.
        $item = ImagingOrderItem::find($data['imaging_order_item_id']);
        if (! $item) {
            return response()->json([
                'message' => 'Unknown study line.',
                'correlation_id' => (string) Str::uuid(),
            ], 404);
        }

        try {
            $item = $service->linkPacs($item, $data['study_uid'], $data['url'] ?? null,
                null, "PACS node {$key->name}");
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'The link was rejected.',
                'errors' => $e->errors(),
                'correlation_id' => (string) Str::uuid(),
            ], 422);
        }

        return response()->json([
            'id' => $item->id,
            'pacs_study_uid' => $item->pacs_study_uid,
            'correlation_id' => (string) Str::uuid(),
        ], 201);
    }
}
