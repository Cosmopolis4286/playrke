<?php

namespace App\Support\Exports;

use App\Domains\Wallet\Contracts\WalletMovementRepositoryInterface;
use App\Domains\Wallet\Models\WalletMovement;
use Illuminate\Contracts\Database\Eloquent\Builder;

/** Definición del export de movimientos de billetera: la usan la descarga directa y el job en cola. */
final class WalletMovementsExport
{
    public const TYPE = 'movimientos-billetera';

    public const HEADERS = [
        'ID', 'Usuario', 'Email', 'Tipo', 'Estado', 'Monto', 'Moneda', 'Referencia',
        'Notas admin', 'Motivo comunicado al jugador', 'Procesado por', 'Asignado a', 'Asignado el',
        'Balance antes', 'Balance después', 'Hash recibo', 'Creado', 'Procesado',
    ];

    /** @param  array<string, mixed>  $filters */
    public static function query(WalletMovementRepositoryInterface $repository, array $filters) : Builder
    {
        return $repository->queryForAdminPanel($filters);
    }

    /** lazyByIdDesc pagina por keyset en bloques de 500 y SÍ eager-loadea cada bloque (cursor() lo ignora). */
    public static function rows(Builder $query) : \Illuminate\Support\LazyCollection
    {
        return $query->reorder()->lazyByIdDesc(500);
    }

    public static function map(WalletMovement $m) : array
    {
        return [
            $m->id,
            trim(($m->user?->first_name ?? '') . ' ' . ($m->user?->last_name ?? '')),
            $m->user?->email,
            $m->type,
            $m->status,
            $m->amount,
            $m->wallet?->currency?->iso_code,
            $m->reference_id,
            $m->admin_notes,
            $m->player_message,
            trim(($m->processedBy?->first_name ?? '') . ' ' . ($m->processedBy?->last_name ?? '')),
            $m->assignedTo ? trim("{$m->assignedTo->first_name} {$m->assignedTo->last_name}") : null,
            $m->assigned_at?->format('Y-m-d H:i:s'),
            $m->balance_before,
            $m->balance_after,
            $m->receipt_hash,
            $m->created_at?->format('Y-m-d H:i:s'),
            $m->processed_at?->format('Y-m-d H:i:s'),
        ];
    }
}
