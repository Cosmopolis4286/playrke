<?php

namespace App\Models;

use App\Traits\SnowflakeId;
use Illuminate\Database\Eloquent\Model;

/**
 * Aceptación (o revocación) de un documento o consentimiento por el usuario, con
 * versión, IP y navegador: prueba de qué aceptó y cuándo.
 */
final class UserConsentEvent extends Model
{
    use SnowflakeId;

    public const TYPE_TOS = 'tos';

    public $timestamps = false;

    protected $casts = ['created_at' => 'datetime'];

    protected $fillable = [
        'user_id', 'type', 'action', 'document_version', 'source', 'ip_address', 'user_agent', 'created_at',
    ];

    protected $table = 'user_consent_events';
}
