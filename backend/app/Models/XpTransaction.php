<?php

namespace App\Models;

use App\Traits\SnowflakeId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Libro de movimientos de XP: cada grant o reversión deja una fila (cantidad con signo, origen, total resultante).
 * Permite explicar el XP de un jugador, reconciliar y medir cuánto XP reparte cada origen.
 *
 * @property string $id
 * @property string $user_id
 * @property int    $amount      positivo = grant, negativo = reversión
 * @property string $source
 * @property int    $total_after
 */
class XpTransaction extends Model
{
    use SnowflakeId;

    public const SOURCE_ACHIEVEMENT = 'achievement';
    public const SOURCE_ADMIN = 'admin';
    public const SOURCE_BRIDGE = 'bridge';
    public const SOURCE_EXTERNAL = 'external_conversion';
    public const SOURCE_GAME = 'game';
    public const SOURCE_MISSION = 'mission';
    public const SOURCE_OTHER = 'other';
    public const SOURCE_REFERRAL = 'referral';
    public const SOURCE_REVERT = 'revert';

    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $casts = [
        'amount' => 'integer',
        'total_after' => 'integer',
        'level_after' => 'integer',
        'created_at' => 'datetime',
    ];

    protected $fillable = ['user_id', 'amount', 'source', 'reason', 'total_after', 'level_after', 'causer_id'];

    protected $keyType = 'string';

    protected $table = 'xp_transactions';

    public function user() : BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
