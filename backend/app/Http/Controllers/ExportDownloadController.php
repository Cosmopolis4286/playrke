<?php

namespace App\Http\Controllers;

use App\Models\ExportLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Descarga de un export generado en cola: enlace firmado, solo para quien lo pidió y mientras no caduque. */
class ExportDownloadController extends Controller
{
    public function __invoke(Request $request, ExportLog $exportLog) : StreamedResponse
    {
        abort_unless($exportLog->user_id !== null && (string) $exportLog->user_id === (string) $request->user()->id, 403);
        abort_if(! $exportLog->file_path || ! $exportLog->expires_at || $exportLog->expires_at->isPast() || ! Storage::disk('local')->exists($exportLog->file_path), 410, 'La exportación ya no está disponible. Genera una nueva.');

        return Storage::disk('local')->download($exportLog->file_path, $exportLog->type . '-' . $exportLog->created_at->format('Y-m-d-His') . '.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
