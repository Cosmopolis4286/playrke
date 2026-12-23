<?php

namespace App\Models;

use App\Traits\SnowflakeId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Vínculo entre un usuario y su chat privado de Telegram.
 *
 * @property string $user_id
 * @property string $chat_id
 * @property bool   $enabled
 */
class TelegramLink extends Model
{
    use SnowflakeId;

    protected $fillable = ['user_id', 'chat_id', 'telegram_username', 'enabled', 'blocked_at', 'linked_at'];

    /** ¿Se le puede escribir ahora? */
    public function canReceive() : bool
    {
        return $this->enabled && $this->blocked_at === null;
    }

    public function user() : BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts() : array
    {
        return ['enabled' => 'boolean', 'blocked_at' => 'datetime', 'linked_at' => 'datetime'];
    }
}
