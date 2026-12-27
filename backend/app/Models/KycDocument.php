<?php

namespace App\Models;

use App\Traits\SnowflakeId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KycDocument extends Model
{
    use SnowflakeId;

    public const DOCUMENT_TYPES = ['dni', 'passport', 'driving_license', 'residence_permit'];
    /** Motivos de rechazo para métricas (el texto libre sigue en rejection_reason). */
    public const REJECTION_CODES = [
        'blurry' => 'Imagen borrosa o ilegible',
        'expired' => 'Documento vencido',
        'mismatch' => 'Datos no coinciden',
        'incomplete' => 'Documento incompleto',
        'suspected_fraud' => 'Sospecha de fraude',
        'other' => 'Otro',
    ];
    public const STATUS_APPROVED = 'approved';

    public const STATUS_PENDING = 'pending';
    public const STATUS_REJECTED = 'rejected';
    /** Solicitud pendiente que el jugador reemplazó con un envío nuevo: no cuenta como rechazo en las métricas. */
    public const STATUS_SUPERSEDED = 'superseded';
    public $incrementing = false;

    protected $casts = [
        'reviewed_at' => 'datetime',
        'id' => 'string',
        'user_id' => 'string',
        'reviewed_by' => 'string',
        // Dato personal sensible: cifrado en base de datos (la búsqueda de duplicados usa document_number_hash).
        'document_number' => \App\Casts\TolerantEncrypted::class,
        'files_purged_at' => 'datetime',
    ];

    protected $fillable = [
        'user_id',
        'document_type',
        'document_number',
        'document_number_hash',
        'files_purged_at',
        'front_path',
        'back_path',
        'selfie_path',
        'status',
        'rejection_reason',
        'rejection_code',
        'reviewed_by',
        'reviewed_at',
    ];
    protected $keyType = 'string';

    protected $table = 'kyc_documents';

    /**
     * Huella (HMAC con la clave de la app) del documento normalizado, para detectar el mismo documento en varias
     * cuentas sin guardar ni indexar el número en claro. Null si no hay número.
     */
    public static function numberHash(string $type, ?string $number) : ?string
    {
        $normalized = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $number));

        return $normalized === '' ? null : hash_hmac('sha256', strtolower($type) . ':' . $normalized, (string) config('app.key'));
    }

    public function user() : BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
