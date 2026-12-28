<?php

namespace App\Jobs;

use App\Domains\Wallet\Contracts\WalletMovementRepositoryInterface;
use App\Models\ExportLog;
use App\Services\NotificationService;
use App\Support\Exports\CsvWriter;
use App\Support\Exports\ExportRowLimitReached;
use App\Support\Exports\WalletMovementsExport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * Genera en cola el CSV completo de movimientos de billetera cuando supera el límite de la petición, lo guarda en
 * storage/app/exports y avisa al usuario con un enlace firmado de descarga. Un solo intento: reintentar duplicaría archivos.
 */
class GenerateWalletMovementsExportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public readonly int $exportLogId)
    {
        $this->onQueue((string) config('exports.queue', 'default'));
    }

    public function failed(Throwable $e) : void
    {
        $log = ExportLog::find($this->exportLogId);
        if ($log) {
            $this->finish($log, ['status' => ExportLog::STATUS_FAILED, 'error' => mb_substr($e->getMessage(), 0, 250)]);
            $this->notify($log, 'Exportación fallida', 'No se pudo generar tu exportación de movimientos. Vuelve a intentarlo con filtros más acotados.');
        }
    }

    public function handle(WalletMovementRepositoryInterface $repository) : void
    {
        $log = ExportLog::find($this->exportLogId);
        if (! $log || $log->status !== ExportLog::STATUS_QUEUED) {
            return;
        }

        $log->update(['status' => ExportLog::STATUS_RUNNING]);
        $started = microtime(true);

        $path = 'exports/' . Str::uuid() . '.csv';
        Storage::disk('local')->makeDirectory('exports');
        $handle = fopen(Storage::disk('local')->path($path), 'w');
        fwrite($handle, "\xEF\xBB\xBF");
        $csv = new CsvWriter($handle, (int) config('exports.queued_max_rows', 1000000));
        $status = ExportLog::STATUS_COMPLETED;

        try {
            $csv->header(WalletMovementsExport::HEADERS);
            $csv->rows(WalletMovementsExport::rows(WalletMovementsExport::query($repository, (array) $log->payload)), [WalletMovementsExport::class, 'map']);
        } catch (ExportRowLimitReached) {
            $csv->truncationNote();
            $status = ExportLog::STATUS_TRUNCATED;
        } finally {
            fclose($handle);
        }

        $this->finish($log, [
            'status' => $status, 'row_count' => $csv->count(), 'file_path' => $path,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'expires_at' => now()->addMinutes((int) config('exports.download_minutes', 1440)),
        ]);

        $url = URL::temporarySignedRoute('exports.download', $log->expires_at, ['exportLog' => $log->id], absolute: false);
        $this->notify($log, 'Exportación lista', 'Tu exportación de movimientos está lista (' . number_format($csv->count()) . ' filas). El enlace caduca en ' . (int) config('exports.download_minutes', 1440) / 60 . ' h.', ['url' => $url]);
    }

    private function finish(ExportLog $log, array $attributes) : void
    {
        $log->update($attributes + ['payload' => null, 'finished_at' => now()]);
    }

    private function notify(ExportLog $log, string $title, string $message, array $data = []) : void
    {
        if ($log->user_id) {
            app(NotificationService::class)->create((string) $log->user_id, 'SYSTEM', $title, $message, $data);
        }
    }
}
