<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Throwable;

/** Una exportación: quién, de qué tipo, cuántas filas y cuánto tardó. Nunca guarda los datos exportados ni los valores de los filtros. */
class ExportLog extends Model
{
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';
    public const STATUS_TRUNCATED = 'truncated';

    public const UPDATED_AT = null;

    protected $casts = ['filter_keys' => 'array', 'payload' => 'array', 'expires_at' => 'datetime', 'finished_at' => 'datetime'];

    protected $fillable = ['user_id', 'type', 'format', 'status', 'row_count', 'duration_ms', 'filter_keys', 'payload', 'file_path', 'expires_at', 'error', 'finished_at'];

    protected $table = 'export_logs';

    /** Registra sin romper nunca la descarga (el registro es secundario). */
    public static function record(array $attributes) : ?self
    {
        try {
            return static::create($attributes + ['format' => 'csv', 'row_count' => 0, 'duration_ms' => 0]);
        } catch (Throwable) {
            return null;
        }
    }

    public function user() : BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
