<?php

namespace App\Services;

use App\Models\KycDocument;
use App\Models\User;
use App\Models\UserSecurityEvent;
use App\Services\Security\SecurityEventRecorder;
use App\Support\ImageSanitizer;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class KycService
{
    public const LEVEL_BASIC = 1;
    public const LEVEL_FULL = 2;

    public const LEVEL_NONE = 0;
    public const STATUS_NONE = 'NONE';
    public const STATUS_PENDING = 'PENDING';
    public const STATUS_REJECTED = 'REJECTED';
    public const STATUS_VERIFIED = 'VERIFIED';

    /**
     * Aprueba un documento PENDIENTE: sube al jugador a verificado (nivel completo).
     *
     * @throws DomainException si el documento ya fue revisado/reemplazado o es del propio revisor
     */
    public function approve(KycDocument $document, User $admin) : void
    {
        $user = DB::transaction(function() use ($document, $admin) {
            $doc = $this->lockReviewable($document, $admin);
            $user = User::whereKey($doc->user_id)->lockForUpdate()->firstOrFail();

            $doc->update([
                'status' => KycDocument::STATUS_APPROVED,
                'reviewed_by' => (string) $admin->id,
                'reviewed_at' => now(),
            ]);

            $user->update([
                'kyc_level' => self::LEVEL_FULL,
                'kyc_status' => self::STATUS_VERIFIED,
                'kyc_verified_at' => now(),
                'kyc_rejection_reason' => null,
            ]);

            return $user;
        });

        $document->refresh();
        $this->afterDecision($user, $document, approved: true);
        Log::info('[KYC] Documento aprobado', ['user_id' => $user->id, 'document_id' => $document->id, 'reviewer_id' => $admin->id]);
    }

    /** Borra archivos del almacenamiento privado de KYC (ignora rutas vacías o que no existen). */
    public function deleteFiles(array $relativePaths) : void
    {
        foreach (array_filter($relativePaths) as $relative) {
            $path = storage_path("app/private/{$relative}");
            if (str_starts_with($relative, 'kyc/') && is_file($path)) {
                @unlink($path);
            }
        }
    }

    public function forgetStats() : void
    {
        \Illuminate\Support\Facades\Cache::forget(\App\Services\Roles\Admin\AdminKycService::STATS_CACHE_KEY);
    }

    /**
     * Rechaza un documento PENDIENTE. Un jugador ya verificado nunca baja de estado por rechazar un documento.
     *
     * @throws DomainException si el documento ya fue revisado/reemplazado o es del propio revisor
     */
    public function reject(KycDocument $document, User $admin, string $reason, ?string $code = null) : void
    {
        $user = DB::transaction(function() use ($document, $admin, $reason, $code) {
            $doc = $this->lockReviewable($document, $admin);
            $user = User::whereKey($doc->user_id)->lockForUpdate()->firstOrFail();

            $doc->update([
                'status' => KycDocument::STATUS_REJECTED,
                'rejection_reason' => $reason,
                'rejection_code' => array_key_exists((string) $code, KycDocument::REJECTION_CODES) ? $code : 'other',
                'reviewed_by' => (string) $admin->id,
                'reviewed_at' => now(),
            ]);

            if ($user->kyc_status !== self::STATUS_VERIFIED) {
                $user->update([
                    'kyc_status' => self::STATUS_REJECTED,
                    'kyc_rejection_reason' => $reason,
                ]);
            }

            return $user;
        });

        $document->refresh();
        $this->afterDecision($user, $document, approved: false);
        Log::info('[KYC] Documento rechazado', ['user_id' => $user->id, 'document_id' => $document->id, 'reviewer_id' => $admin->id]);
    }

    public function statusForUser(User $user) : array
    {
        $pending = KycDocument::where('user_id', $user->id)
            ->where('status', KycDocument::STATUS_PENDING)
            ->latest()
            ->first();

        return [
            'kyc_level' => $user->kyc_level,
            'kyc_status' => $user->kyc_status,
            'kyc_verified_at' => $user->kyc_verified_at,
            'rejection_reason' => $user->kyc_rejection_reason,
            'has_pending' => (bool) $pending,
            'submitted_at' => $pending?->created_at,
        ];
    }

    /**
     * Guarda un envío nuevo. Los archivos pendientes anteriores del jugador se marcan "superseded" y se borran del disco.
     *
     * @throws DomainException tipo inválido, ya verificado o tope diario de envíos
     */
    public function submitDocument(
        User $user,
        string $documentType,
        string $documentNumber,
        UploadedFile $front,
        ?UploadedFile $back = null,
        ?UploadedFile $selfie = null,
    ) : KycDocument {
        if (! in_array($documentType, KycDocument::DOCUMENT_TYPES, true)) {
            throw new DomainException("Tipo de documento inválido: {$documentType}");
        }

        if ($user->kyc_status === self::STATUS_VERIFIED) {
            throw new DomainException('Tu identidad ya ha sido verificada.');
        }

        $max = (int) config('kyc.max_submissions_per_day', 5);
        if ($max > 0 && KycDocument::where('user_id', $user->id)->where('created_at', '>=', now()->subDay())->count() >= $max) {
            throw new DomainException('Has alcanzado el máximo de envíos por día. Inténtalo de nuevo mañana.');
        }

        $frontPath = $this->storeFile($front, $user->id, 'front');
        $backPath = $back ? $this->storeFile($back, $user->id, 'back') : null;
        $selfiePath = $selfie ? $this->storeFile($selfie, $user->id, 'selfie') : null;

        $replaced = [];

        try {
            $document = DB::transaction(function() use ($user, $documentType, $documentNumber, $frontPath, $backPath, $selfiePath, &$replaced) {
                // Las solicitudes pendientes anteriores quedan reemplazadas (no cuentan como rechazos en las métricas).
                $previous = KycDocument::where('user_id', $user->id)->where('status', KycDocument::STATUS_PENDING)->lockForUpdate()->get();
                foreach ($previous as $old) {
                    $replaced[] = $old->only(['front_path', 'back_path', 'selfie_path']);
                    $old->update(['status' => KycDocument::STATUS_SUPERSEDED, 'rejection_reason' => 'Reemplazado por nueva solicitud']);
                }

                $document = KycDocument::create([
                    'user_id' => (string) $user->id,
                    'document_type' => $documentType,
                    'document_number' => $documentNumber,
                    'document_number_hash' => KycDocument::numberHash($documentType, $documentNumber),
                    'front_path' => $frontPath,
                    'back_path' => $backPath,
                    'selfie_path' => $selfiePath,
                    'status' => KycDocument::STATUS_PENDING,
                ]);

                $user->update(['kyc_status' => self::STATUS_PENDING]);

                return $document;
            });
        } catch (Throwable $e) {
            // Si falla el guardado no quedan archivos sueltos de este intento.
            $this->deleteFiles([$frontPath, $backPath, $selfiePath]);

            throw $e;
        }

        foreach ($replaced as $paths) {
            $this->deleteFiles(array_values($paths));
        }

        $this->forgetStats();

        Log::info('[KYC] Documento enviado para revisión', [
            'user_id' => $user->id,
            'document_id' => $document->id,
            'type' => $documentType,
        ]);

        return $document;
    }

    /** Aviso al jugador (notificación + evento de seguridad) y caché de estadísticas fuera de fecha. */
    private function afterDecision(User $user, KycDocument $document, bool $approved) : void
    {
        $this->forgetStats();

        try {
            app(NotificationService::class)->create(
                userId: (string) $user->id,
                type: 'SYSTEM',
                title: $approved ? '✅ Identidad verificada' : '❌ Verificación de identidad rechazada',
                message: $approved
                    ? 'Revisamos tu documento y tu identidad ya está verificada. Tus límites aumentaron.'
                    : 'No pudimos verificar tu documento: ' . ($document->rejection_reason ?: 'revisa los datos') . '. Puedes enviarlo de nuevo desde tu perfil.',
                data: ['url' => '/profile?tab=security'],
            );
            app(SecurityEventRecorder::class)->record(
                $user,
                $approved ? UserSecurityEvent::KYC_APPROVED : UserSecurityEvent::KYC_REJECTED,
                null,
                ['document_id' => (string) $document->id, 'reviewer_id' => (string) $document->reviewed_by],
            );
        } catch (Throwable $e) {
            // El aviso es best-effort: la decisión ya está guardada.
            Log::warning('[KYC] No se pudo avisar al jugador de la decisión', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }

    private function lockReviewable(KycDocument $document, User $admin) : KycDocument
    {
        $doc = KycDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();

        if ($doc->status !== KycDocument::STATUS_PENDING) {
            throw new DomainException('Este documento ya fue revisado o fue reemplazado por un envío más reciente.');
        }

        if ((string) $doc->user_id === (string) $admin->id) {
            throw new DomainException('No puedes revisar tu propio documento.');
        }

        return $doc;
    }

    private function storeFile(UploadedFile $file, string $userId, string $role) : string
    {
        // La extensión sale del CONTENIDO (no del nombre que manda el cliente).
        $extension = $file->guessExtension() ?: $file->getClientOriginalExtension();
        $name = Str::uuid() . '.' . $extension;
        $dest = storage_path("app/private/kyc/{$userId}");

        if (! is_dir($dest)) {
            mkdir($dest, 0750, true);
        }

        $file->move($dest, $name);
        ImageSanitizer::stripMetadata("{$dest}/{$name}");

        return "kyc/{$userId}/{$name}";
    }
}
