<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Models;

use App\Models\BaseModel;
use Illuminate\Database\Eloquent\Model;

/** Indicio de posible trampa en una partida terminada; solo para revisión humana. */
class TriviaIntegritySignal extends Model
{
    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $casts = ['count' => 'integer', 'detail' => 'array', 'created_at' => 'datetime'];

    protected $connection = 'pgsql_trivia';

    protected $guarded = [];

    protected $keyType = 'string';

    protected $table = 'trivia_integrity_signals';

    protected static function booted() : void
    {
        static::creating(function(self $signal) : void {
            $signal->id ??= BaseModel::generateSnowflakeId();
        });
    }
}
