<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

/** Elige la letra de cada ronda sin repetir las ya usadas en la partida. */
final class StopLetterPicker
{
    /**
     * @param list<string> $used   letras ya usadas en la partida
     * @param ?string      $locale idioma de la sala (por defecto config('stop.default_locale'))
     */
    public function pick(array $used, bool $hard = false, ?string $locale = null) : string
    {
        $letters = (array) (config('stop.letters.' . ($locale ?? config('stop.default_locale'))) ?? config('stop.letters.' . config('stop.default_locale')));
        $pool = (array) $letters['classic'];
        if ($hard) {
            $pool = array_merge($pool, (array) $letters['hard']);
        }

        $available = array_values(array_diff($pool, $used));
        // Si se agotaron (más rondas que letras), se reinicia el repertorio.
        $available = $available === [] ? $pool : $available;

        return $available[random_int(0, count($available) - 1)];
    }
}
