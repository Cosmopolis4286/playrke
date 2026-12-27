<?php

namespace App\Console\Commands;

use App\Models\KycDocument;
use App\Services\Commands\CommandService;
use App\Services\KycService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Retención de documentos de identidad (config/kyc.php):
 *  1. Borra los archivos de documentos RECHAZADOS pasados N días (y, si se configura, de los aprobados). La fila se
 *     conserva como historial, marcada con files_purged_at y sin rutas.
 *  2. Borra archivos HUÉRFANOS en storage/app/private/kyc (usuario eliminado, solicitud reemplazada o intento fallido)
 *     con más de un día, que ninguna fila referencia.
 *  3. Purga los registros de acceso más antiguos que KYC_ACCESS_LOG_DAYS.
 */
class KycPruneCommand extends Command
{
    private const CHUNK = 200;

    protected $description = 'Borra archivos KYC vencidos o huérfanos y registros de acceso antiguos (retención configurable)';
    protected $signature = 'kyc:prune';

    public function handle(KycService $kyc) : void
    {
        $status = 'SUCCESS';

        try {
            $purged = $this->purgeExpired($kyc, KycDocument::STATUS_REJECTED, (int) config('kyc.retention.rejected_days', 180));
            $approvedDays = config('kyc.retention.approved_days');
            if ($approvedDays !== null) {
                $purged += $this->purgeExpired($kyc, KycDocument::STATUS_APPROVED, (int) $approvedDays);
            }
            $purged += $this->purgeExpired($kyc, KycDocument::STATUS_SUPERSEDED, 30);
            $orphans = $this->purgeOrphans($kyc);
            $logs = DB::table('kyc_access_logs')->where('created_at', '<', now()->subDays((int) config('kyc.retention.access_log_days', 730)))->delete();

            $output = "KYC: {$purged} documento(s) con archivos vencidos borrados, {$orphans} archivo(s) huérfano(s), {$logs} registro(s) de acceso antiguos.";
        } catch (Throwable $e) {
            $status = 'ERROR';
            $output = sprintf('Error al ejecutar la tarea: %s en archivo %s línea %d', $e->getMessage(), $e->getFile(), $e->getLine());
            $this->error($output);
        }

        try {
            app(CommandService::class)->logCommandExecution($this->signature, $output, $status);
        } catch (Throwable $logEx) {
            $this->error('No se pudo registrar la ejecución del comando: ' . $logEx->getMessage());
        }

        if ($status === 'SUCCESS') {
            $this->info($output);
        }
    }

    private function purgeExpired(KycService $kyc, string $status, int $days) : int
    {
        if ($days <= 0) {
            return 0;
        }

        $count = 0;
        KycDocument::where('status', $status)
            ->whereNull('files_purged_at')
            ->where(fn ($q) => $q->where('reviewed_at', '<', now()->subDays($days))->orWhere(fn ($q2) => $q2->whereNull('reviewed_at')->where('created_at', '<', now()->subDays($days))))
            ->chunkById(self::CHUNK, function($docs) use ($kyc, &$count) {
                foreach ($docs as $doc) {
                    $kyc->deleteFiles([$doc->front_path, $doc->back_path, $doc->selfie_path]);
                    // front_path no admite null: queda vacío, y el visor responde 404 por "sin archivo".
                    $doc->update(['front_path' => '', 'back_path' => null, 'selfie_path' => null, 'files_purged_at' => now()]);
                    $count++;
                }
            });

        return $count;
    }

    private function purgeOrphans(KycService $kyc) : int
    {
        $root = storage_path('app/private/kyc');
        if (! is_dir($root)) {
            return 0;
        }

        $deleted = 0;
        foreach (File::directories($root) as $dir) {
            $userId = basename($dir);
            $referenced = KycDocument::where('user_id', $userId)->get(['front_path', 'back_path', 'selfie_path'])
                ->flatMap(fn ($d) => [$d->front_path, $d->back_path, $d->selfie_path])->filter()->flip();

            foreach (File::files($dir) as $file) {
                $relative = "kyc/{$userId}/" . $file->getFilename();
                // Más de un día: un archivo recién subido aún puede estar a mitad de guardarse.
                if (! $referenced->has($relative) && $file->getMTime() < now()->subDay()->getTimestamp()) {
                    $kyc->deleteFiles([$relative]);
                    $deleted++;
                }
            }

            if (count(File::files($dir)) === 0) {
                @rmdir($dir);
            }
        }

        return $deleted;
    }
}
