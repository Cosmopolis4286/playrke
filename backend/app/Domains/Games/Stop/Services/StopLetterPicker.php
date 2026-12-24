<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

/** Elige la letra de cada ronda sin repetir las ya usadas en la partida. */
final class StopLetterPicker
{
    /**
     * Letras posibles para la siguiente ronda, en orden aleatorio. Si ya se usaron todas
     * (más rondas que letras), el repertorio se reinicia.
     *
     * @param list<string> $used   letras ya usadas en la partida
     * @param ?string      $locale idioma de la sala (por defecto config('stop.default_locale'))
     *
     * @return list<string>
     */
    public function candidates(array $used, bool $hard = false, ?string $locale = null) : array
    {
        $letters = (array) (config('stop.letters.' . ($locale ?? config('stop.default_locale'))) ?? config('stop.letters.' . config('stop.default_locale')));
        $pool = (array) $letters['classic'];
        if ($hard) {
            $pool = array_merge($pool, (array) $letters['hard']);
        }

        $available = array_values(array_diff($pool, $used));
        $available = $available === [] ? $pool : $available;
        shuffle($available);

        return $available;
    }

    /** @param list<string> $used letras ya usadas en la partida */
    public function pick(array $used, bool $hard = false, ?string $locale = null) : string
    {
        return $this->candidates($used, $hard, $locale)[0];
    }
}
