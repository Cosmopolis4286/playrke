<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Relleno de datos: lleva external_players.phone a la forma canónica de
 * App\Services\Roles\Player\External\ExternalPlayerPhone (sin espacios ni
 * signos salvo un "+" inicial, máx. 20). Antes de normalizar al crear, se
 * guardaba el texto crudo ("+58 412-123 4567"), así que el mismo número
 * quedaba en filas con formatos distintos.
 *
 * Idempotente (solo toca filas que cambian). No reconstruye
 * user_purchase_codes.phone: esas filas se truncaron a 14 caracteres y el
 * original no es recuperable.
 */
return new class extends Migration
{
    public function down() : void
    {
        // Sin reversa: el formato crudo original no se conserva.
    }

    public function up() : void
    {
        DB::table('external_players')
            ->select(['id', 'phone'])
            ->orderBy('id')
            ->chunk(500, function($rows) {
                foreach ($rows as $row) {
                    $normalized = $this->normalize((string) $row->phone);

                    if ($normalized !== '' && $normalized !== $row->phone) {
                        DB::table('external_players')->where('id', $row->id)->update(['phone' => $normalized]);
                    }
                }
            });
    }

    /** Misma regla que ExternalPlayerPhone::normalize(), sin depender de la clase. */
    private function normalize(string $phone) : string
    {
        $phone = trim($phone);
        $plus = str_starts_with($phone, '+') ? '+' : '';

        return substr($plus . (preg_replace('/\D/', '', $phone) ?? ''), 0, 20);
    }
};
