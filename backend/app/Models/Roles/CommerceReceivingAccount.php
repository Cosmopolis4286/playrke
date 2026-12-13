<?php

namespace App\Models\Roles;

use App\Models\Currency;
use App\Traits\SnowflakeId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cuenta donde la comercializadora recibe las remesas de sus agencias.
 */
class CommerceReceivingAccount extends Model
{
    use SnowflakeId;

    protected $casts = [
        'id' => 'string',
        'commerce_id' => 'string',
        'currency_id' => 'string',
    ];

    protected $fillable = [
        'commerce_id', 'currency_id', 'method', 'label', 'bank_name', 'holder_name',
        'holder_document', 'account_identifier', 'status',
    ];

    protected $table = 'commerce_receiving_accounts';

    public function currency() : BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency_id');
    }

    public function toArrayForUi() : array
    {
        return [
            'id' => (string) $this->id,
            'currency_id' => (string) $this->currency_id,
            'currency_code' => $this->currency?->iso_code,
            'method' => $this->method,
            'label' => $this->label,
            'bank_name' => $this->bank_name,
            'holder_name' => $this->holder_name,
            'holder_document' => $this->holder_document,
            'account_identifier' => $this->account_identifier,
            'status' => $this->status,
        ];
    }
}
