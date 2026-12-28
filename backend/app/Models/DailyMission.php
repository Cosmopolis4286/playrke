<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

/**
 * Catálogo de misiones diarias — ver DailyMissionService para la lógica de
 * progreso/desbloqueo. Modelo delgado a propósito, sin lógica de negocio.
 *
 * @property string      $id
 * @property string      $code
 * @property string      $name
 * @property string|null $description
 * @property string      $requirement_type games_played | games_won
 * @property int         $target
 * @property int         $xp_reward
 * @property bool        $is_active
 */
class DailyMission extends Model
{
    use \App\Traits\SnowflakeId;

    public const CACHE_KEY = 'daily-missions:active-definitions';

    public const REQUIREMENT_GAMES_PLAYED = 'games_played';
    public const REQUIREMENT_GAMES_WON = 'games_won';
    public $incrementing = false;

    protected $casts = [
        'target' => 'integer',
        'xp_reward' => 'integer',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected $fillable = [
        'code',
        'name',
        'description',
        'requirement_type',
        'target',
        'xp_reward',
        'is_active',
        'sort_order',
    ];
    protected $keyType = 'string';
    protected $primaryKey = 'id';

    protected $table = 'daily_missions';

    /** Misiones activas ordenadas, cacheadas 10 min: se leían en cada fin de partida y en cada carga de página. */
    public static function activeCached() : Collection
    {
        return Cache::remember(self::CACHE_KEY, 600, fn () => static::active()->orderBy('sort_order')->get());
    }

    protected static function booted() : void
    {
        // El catálogo se cachea: cualquier cambio (target, XP, activar/desactivar) lo invalida.
        $forget = static fn () => Cache::forget(self::CACHE_KEY);
        static::saved($forget);
        static::deleted($forget);
    }

    public function progress() : HasMany
    {
        return $this->hasMany(UserDailyMissionProgress::class, 'daily_mission_id');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
