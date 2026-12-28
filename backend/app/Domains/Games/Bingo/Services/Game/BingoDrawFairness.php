<?php

namespace App\Domains\Games\Bingo\Services\Game;

use App\Domains\Games\Bingo\Models\Round\BingoRound;
use App\Domains\Games\Bingo\ValueObjects\BingoVariant;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Sorteo verificable (compromiso + revelación).
 *
 * Al elegir la primera ficha de una ronda se genera una semilla secreta de 32 bytes y se publica su sha256
 * (draw_commitment). Cada ficha se deriva de la semilla: intento a → HMAC-SHA256(semilla, "pick:a") módulo las fichas
 * que faltan (en orden ascendente). Al terminar la ronda se revela la semilla; cualquiera puede comprobar que el hash
 * coincide y recalcular cada ficha. Las fichas elegidas a mano por el presentador no se derivan (pick_attempt null) y
 * se informan como tales.
 *
 * La semilla vive en la caché (no en la base) hasta que termina la ronda, para que quien solo lea la base de datos no
 * conozca las fichas futuras (el motivo por el que la secuencia no se pregenera). Si la caché pierde la semilla a mitad
 * de ronda, el sorteo sigue con random_int() y esas fichas quedan marcadas como no verificables.
 */
class BingoDrawFairness
{
    private const SEED_TTL_SECONDS = 86400;

    /** Índice (0..count-1) del intento $attempt para la semilla dada. */
    public static function index(string $seed, int $attempt, int $count) : int
    {
        $digest = hash_hmac('sha256', "pick:{$attempt}", $seed, true);
        $n = unpack('J', substr($digest, 0, 8))[1] & PHP_INT_MAX;

        return $n % $count;
    }

    private static function seedKey(string $roundId) : string
    {
        return "bingo:fair:seed:{$roundId}";
    }

    /** Publica el compromiso de la ronda (idempotente). Devuelve el hash o null si no se pudo. */
    public function commit(string $roundId) : ?string
    {
        $round = BingoRound::query()->find($roundId);
        if (! $round) {
            return null;
        }
        if ($round->draw_commitment) {
            return (string) $round->draw_commitment;
        }

        $seed = bin2hex(random_bytes(32));
        Cache::put(self::seedKey($roundId), $seed, self::SEED_TTL_SECONDS);
        $round->forceFill(['draw_commitment' => hash('sha256', $seed)])->saveQuietly();

        return (string) $round->draw_commitment;
    }

    /**
     * Elige la próxima ficha con la semilla de la ronda.
     *
     * @param int[] $drawn
     *
     * @return array{chip: int, attempt: int}|null null si no hay semilla (el llamador usa random_int)
     */
    public function pick(string $roundId, int $totalChips, array $drawn) : ?array
    {
        $this->commit($roundId);

        $seed = Cache::get(self::seedKey($roundId));
        if (! is_string($seed) || $seed === '') {
            Log::warning('[BingoDrawFairness] Semilla no disponible: la ficha no será verificable', ['round_id' => $roundId]);

            return null;
        }

        $remaining = array_values(array_diff(range(1, $totalChips), $drawn));
        if ($remaining === []) {
            return null;
        }

        $counterKey = "bingo:fair:attempt:{$roundId}";
        Cache::add($counterKey, 0, self::SEED_TTL_SECONDS);
        $attempt = (int) Cache::increment($counterKey);

        return ['chip' => $remaining[self::index($seed, $attempt, count($remaining))], 'attempt' => $attempt];
    }

    /** Guarda la semilla en la ronda (la revela) y la quita de la caché. Idempotente. */
    public function reveal(string $roundId) : void
    {
        $round = BingoRound::query()->find($roundId);
        if (! $round || $round->draw_seed || ! $round->draw_commitment) {
            return;
        }

        $seed = Cache::get(self::seedKey($roundId));
        if (is_string($seed) && hash('sha256', $seed) === $round->draw_commitment) {
            $round->forceFill(['draw_seed' => $seed])->saveQuietly();
            Cache::forget(self::seedKey($roundId));
            Cache::forget("bingo:fair:attempt:{$roundId}");
        }
    }

    /**
     * Datos públicos de equidad de una ronda: el compromiso siempre; la semilla y la verificación solo al terminar.
     *
     * @return array<string, mixed>
     */
    public function summary(BingoRound $round, string $variant) : array
    {
        $out = ['commitment' => $round->draw_commitment, 'revealed' => false];

        if ($round->status !== 'FINISHED' || ! $round->draw_seed) {
            return $out;
        }

        $seed = (string) $round->draw_seed;
        $total = BingoVariant::totalChips($variant);
        $draws = $round->draws()->orderBy('time')->orderBy('created_at')->orderBy('id')->get(['chip', 'pick_attempt']);

        $drawn = [];
        $verified = $manual = $mismatch = 0;
        foreach ($draws as $draw) {
            $chip = (int) $draw->chip;
            if ($draw->pick_attempt === null) {
                $manual++;
            } else {
                $remaining = array_values(array_diff(range(1, $total), $drawn));
                $expected = $remaining === [] ? null : $remaining[self::index($seed, (int) $draw->pick_attempt, count($remaining))];
                if ($expected === $chip) {
                    $verified++;
                } else {
                    $mismatch++;
                    // La cadena sigue con la ficha que la semilla habría dado: una ficha alterada no contamina las demás.
                    $chip = $expected ?? $chip;
                }
            }
            $drawn[] = $chip;
        }

        return $out + [
            'seed' => $seed,
            'commitment_valid' => hash('sha256', $seed) === $round->draw_commitment,
            'draws' => count($draws),
            'verified' => $verified,
            'manual' => $manual,
            'mismatched' => $mismatch,
            'method' => 'chip = faltantes_ascendentes[ HMAC-SHA256(seed, "pick:" + intento) primeros 8 bytes (uint64, sin signo) % cantidad_faltantes ]',
        ];
    }
}
