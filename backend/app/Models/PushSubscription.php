<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un navegador del usuario suscrito a Web Push. Las claves p256dh/auth se guardan cifradas. */
class PushSubscription extends Model
{
    protected $casts = [
        'p256dh' => 'encrypted',
        'auth' => 'encrypted',
        'failures' => 'integer',
        'last_success_at' => 'datetime',
    ];

    protected $fillable = ['user_id', 'endpoint_hash', 'endpoint', 'p256dh', 'auth', 'user_agent', 'failures', 'last_success_at'];

    protected $hidden = ['p256dh', 'auth', 'endpoint'];

    protected $table = 'push_subscriptions';

    public static function hashEndpoint(string $endpoint) : string
    {
        return hash('sha256', $endpoint);
    }

    public function user() : BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
