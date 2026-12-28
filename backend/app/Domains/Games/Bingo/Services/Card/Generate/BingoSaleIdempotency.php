<?php

namespace App\Domains\Games\Bingo\Services\Card\Generate;

use App\Domains\Games\Bingo\Exceptions\Card\BingoCardGenerateException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Idempotencia en base de datos de la venta del punto de venta.
 *
 * begin():    reserva la clave (fila PROCESSING). Si ya existe: la misma venta terminada devuelve su respuesta
 *             (replay, sin cobrar de nuevo); otra venta con la misma clave se rechaza; una en curso responde 409, salvo
 *             que lleve más de `bingo.sale_idempotency_stale_seconds` abandonada (proceso caído), que se retoma.
 * complete(): pasa a DONE guardando la respuesta; se llama DENTRO de la transacción de la venta.
 * abandon():  borra la reserva cuando la venta falló, para que el reintento pueda venderse.
 */
class BingoSaleIdempotency
{
    /** Contador diario de ventas repetidas que se respondieron sin duplicar (para Negocio › Sorteos en vivo). */
    public const REPLAY_COUNTER = 'bingo_sale_idem:replays:';
    public const TABLE = 'bingo_sale_idempotency';

    public static function replays(string $date) : int
    {
        return (int) Cache::get(self::REPLAY_COUNTER . $date, 0);
    }

    public function abandon(int $id) : void
    {
        DB::table(self::TABLE)->where('id', $id)->where('status', 'PROCESSING')->delete();
    }

    /**
     * @return array{state: 'new', id: int}|array{state: 'replay', response: array<string, mixed>}
     */
    public function begin(string $sellerId, string $key, string $fingerprint) : array
    {
        $keyHash = hash('sha256', $key);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $id = DB::table(self::TABLE)->insertGetId([
                    'seller_user_id' => $sellerId, 'key_hash' => $keyHash, 'request_hash' => $fingerprint,
                    'status' => 'PROCESSING', 'created_at' => now(), 'updated_at' => now(),
                ]);

                return ['state' => 'new', 'id' => (int) $id];
            } catch (UniqueConstraintViolationException) {
                $row = DB::table(self::TABLE)->where('seller_user_id', $sellerId)->where('key_hash', $keyHash)->first();
                if (! $row) {
                    continue; // la borró un abandon() entre medias: se reintenta la reserva
                }

                if (! hash_equals((string) $row->request_hash, $fingerprint)) {
                    throw BingoCardGenerateException::idempotencyKeyReused();
                }

                if ($row->status === 'DONE') {
                    $this->countReplay();

                    return ['state' => 'replay', 'response' => (array) json_decode((string) $row->response, true)];
                }

                // PROCESSING: en curso, o abandonada por un proceso que murió antes de vender.
                $stale = now()->subSeconds((int) config('bingo.sale_idempotency_stale_seconds', 60));
                $taken = DB::table(self::TABLE)->where('id', $row->id)->where('status', 'PROCESSING')->where('updated_at', '<=', $stale)
                    ->update(['updated_at' => now()]);

                if ($taken === 1) {
                    return ['state' => 'new', 'id' => (int) $row->id];
                }

                throw BingoCardGenerateException::duplicateSubmission();
            }
        }

        throw BingoCardGenerateException::duplicateSubmission();
    }

    /** Se llama dentro de la transacción de la venta: si la venta se revierte, la marca también. */
    public function complete(int $id, array $response) : void
    {
        DB::table(self::TABLE)->where('id', $id)->update(['status' => 'DONE', 'response' => json_encode($response), 'updated_at' => now()]);
    }

    public function prune(int $days) : int
    {
        return DB::table(self::TABLE)->where('created_at', '<', now()->subDays($days))->delete();
    }

    private function countReplay() : void
    {
        try {
            $key = self::REPLAY_COUNTER . now()->format('Y-m-d');
            Cache::add($key, 0, now()->addDays(35));
            Cache::increment($key);
        } catch (Throwable) {
            // las métricas nunca bloquean una venta
        }
    }
}
