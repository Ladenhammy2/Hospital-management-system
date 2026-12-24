<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Support\Facades\Response as FacadeResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Shared CSV streaming for report exports — one fputcsv call per row.
 *  Replaces the per-controller csv() copies so every *ReportController
 *  exports the same way. */
trait StreamsCsv
{
    protected function streamCsv(string $filename, array $rows): StreamedResponse
    {
        return FacadeResponse::streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
        ]);
    }
}
