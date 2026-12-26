<?php

namespace App\Console\Commands;

use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Services\Room\BingoPrizePoolShareGuard;
use Illuminate\Console\Command;

/**
 * Auditoría de SOLO LECTURA de salas de Bingo cuyo reparto de comisiones deja
 * el bote de premios en negativo (o ya lo dejó).
 *
 * Dos tipos de hallazgo:
 * - BOTE NEGATIVO: bingo_rooms.prize_pool < 0 — una venta ya lo dejó así.
 * - CONFIGURACIÓN: RKE + sala + jackpot + tasa de la comercializadora creadora
 *   > 100 en una sala aún abierta (ACTIVE / IN_PROGRESS). Las ventas nuevas de
 *   esa sala se rechazan hasta corregir la configuración.
 *
 * No corrige nada: bajar una comisión o un jackpot es una decisión de negocio
 * que se toma editando la sala. Exit code 1 si hay hallazgos (usable como
 * chequeo post-deploy).
 */
class AuditBingoPrizePoolShareCommand extends Command
{
    protected $description = 'Lista salas de Bingo con bote negativo o con comisiones (RKE + sala + jackpot + red) que superan el 100%';
    protected $signature = 'bingo:audit-prize-pool-shares';

    public function handle() : int
    {
        $findings = [];

        BingoRoom::query()
            ->with(['config:room_id,room_commission,jackpot_pct,jackpot_type_id', 'status:id,code'])
            ->chunkById(500, function($rooms) use (&$findings) {
                foreach ($rooms as $room) {
                    $config = $room->config;
                    $open = in_array($room->status?->code, ['ACTIVE', 'IN_PROGRESS'], true);

                    if ((float) $room->prize_pool < 0) {
                        $findings[] = [
                            'BOTE NEGATIVO', (string) $room->id, (string) $room->uuid_code,
                            number_format((float) $room->prize_pool, 2),
                            'Revisar las ventas de la sala y corregir las comisiones',
                        ];

                        continue;
                    }

                    if (! $open || ! $config) {
                        continue;
                    }

                    $jackpotPct = $config->jackpot_type_id ? (float) $config->jackpot_pct : 0.0;
                    $message = BingoPrizePoolShareGuard::violationMessage(
                        (float) $config->room_commission,
                        $jackpotPct,
                        $room->creator_user_id,
                    );

                    if ($message !== null) {
                        $findings[] = ['CONFIGURACIÓN', (string) $room->id, (string) $room->uuid_code, '—', $message];
                    }
                }
            });

        if ($findings === []) {
            $this->info('✔ Ninguna sala con bote negativo ni con comisiones por encima del 100%.');

            return self::SUCCESS;
        }

        // Desde el scheduler nadie lee la tabla de abajo: deja constancia en el log para las alertas.
        \Illuminate\Support\Facades\Log::warning('[bingo:audit-prize-pool-shares] Salas con bote negativo o comisiones inconsistentes', [
            'count' => count($findings),
            'rooms' => array_slice(array_column($findings, 1), 0, 50),
        ]);

        $this->warn(count($findings) . ' hallazgo(s):');
        $this->table(['Tipo', 'Sala', 'Código', 'Bote', 'Detalle'], $findings);

        return self::FAILURE;
    }
}
