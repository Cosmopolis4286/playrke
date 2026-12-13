<?php

namespace App\Domains\Games\Bingo\Models\Remittance;

use App\Models\Currency;
use App\Models\Roles\Commerce;
use App\Models\Roles\CommerceReceivingAccount;
use App\Models\Roles\Subsidiary;
use App\Traits\SnowflakeId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Remesa de una agencia a su comercializadora por pagos de jugadores externos
 * que la propia agencia validó. PENDING (declarada) → CONFIRMED / DISPUTED
 * (resuelta por la comercializadora). Ver AgencyRemittanceService.
 */
final class BingoAgencyRemittance extends Model
{
    use SnowflakeId;


    public const DISK = 'local';
    public const DIRECTORY = 'private/remittances/bingo';
    public const STATUS_CONFIRMED = 'CONFIRMED';
    public const STATUS_DISPUTED = 'DISPUTED';
    public const STATUS_PENDING = 'PENDING';

    protected $casts = [
        'id' => 'string',
        'subsidiary_id' => 'string',
        'commerce_id' => 'string',
        'currency_id' => 'string',
        'receiving_account_id' => 'string',
        'amount' => 'decimal:2',
        'resolved_at' => 'datetime',
    ];

    protected $fillable = [
        'subsidiary_id', 'commerce_id', 'currency_id', 'receiving_account_id', 'amount', 'reference',
        'proof_path', 'notes', 'status', 'created_by_user_id', 'resolved_by_user_id', 'resolved_at', 'resolution_notes',
    ];

    protected $table = 'bingo_agency_remittances';

    public function commerce() : BelongsTo
    {
        return $this->belongsTo(Commerce::class, 'commerce_id');
    }

    public function currency() : BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency_id');
    }

    public function receivingAccount() : BelongsTo
    {
        return $this->belongsTo(CommerceReceivingAccount::class, 'receiving_account_id');
    }

    public function subsidiary() : BelongsTo
    {
        return $this->belongsTo(Subsidiary::class, 'subsidiary_id');
    }
}
