<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Models\Currency;

/**
 * Opciones de Trivia PvP (monedas con entradas, tamaños de mesa, comisión y reparto) y la vista previa del premio que ve
 * el jugador antes de buscar partida. Los valores vienen de `TriviaPvpSettings` (lo que guardó el administrador sobre `config('trivia.pvp')`); nada se guarda aquí.
 */
final class TriviaPvpOptions
{
    public function __construct(private readonly TriviaPvpSettings $settings)
    {
    }

    /** ¿La combinación está permitida? (moneda, entrada y tamaño) */
    public function allows(string $currencyId, float $entry, int $size) : bool
    {
        if (! in_array($size, $this->sizes(), true)) {
            return false;
        }

        foreach ($this->currencies() as $currency) {
            if ($currency['currency_id'] === $currencyId) {
                foreach ($currency['entries'] as $allowed) {
                    if (abs($allowed - $entry) < 0.00000001) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Monedas con entradas ofrecidas (las que existen y están activas), en el orden de la config.
     *
     * @return array<int, array{currency_id: string, iso: string, symbol: string, entries: array<int, float>}>
     */
    public function currencies() : array
    {
        $entries = (array) $this->settings->all()['entries'];
        if ($entries === []) {
            return [];
        }

        $rows = Currency::query()->whereIn('iso_code', array_keys($entries))->where('status', 'ACTIVE')->get(['id', 'iso_code', 'symbol'])->keyBy('iso_code');
        $out = [];

        foreach ($entries as $iso => $amounts) {
            $currency = $rows->get((string) $iso);
            $amounts = array_values(array_unique(array_filter(array_map('floatval', (array) $amounts), fn ($a) => $a > 0)));
            sort($amounts);

            if ($currency && $amounts !== []) {
                $out[] = ['currency_id' => (string) $currency->id, 'iso' => (string) $currency->iso_code, 'symbol' => (string) ($currency->symbol ?? ''), 'entries' => $amounts];
            }
        }

        return $out;
    }

    public function enabled() : bool
    {
        return (bool) $this->settings->all()['enabled'];
    }

    /**
     * Reparto del pozo neto: puestos con su fracción (suman 1). Sin configuración para el tamaño, el ganador se lo lleva todo.
     *
     * @return array<int, array{rank: int, percent: float}>
     */
    public function payoutSplit(int $size) : array
    {
        $raw = array_values(array_filter(array_map('floatval', (array) (((array) $this->settings->all()['payouts'])[(string) $size] ?? [100])), fn ($p) => $p > 0));
        $raw = array_slice($raw, 0, max(1, $size - 1));
        $sum = array_sum($raw);

        if ($raw === [] || $sum <= 0) {
            return [['rank' => 1, 'percent' => 1.0]];
        }

        $out = [];
        foreach ($raw as $i => $percent) {
            $out[] = ['rank' => $i + 1, 'percent' => round($percent / $sum, 8)];
        }

        return $out;
    }

    /**
     * Lo que se juega en una mesa: pozo bruto (entrada × jugadores), comisión de la casa y premio de cada puesto.
     * Ej.: entrada 5 × 10 jugadores → pozo 50, comisión 5 (10 %), el ganador cobra 45.
     *
     * @return array{size: int, opponents: int, entry: float, pot: float, rake_percent: float, rake: float, net: float, prizes: array<int, array{rank: int, amount: float}>}
     */
    public function preview(float $entry, int $size) : array
    {
        $pot = round($entry * $size, 8);
        $rake = round($pot * $this->rakePercent() / 100, 8);
        $net = round($pot - $rake, 8);

        return [
            'size' => $size,
            'opponents' => $size - 1,
            'entry' => $entry,
            'pot' => $pot,
            'rake_percent' => $this->rakePercent(),
            'rake' => $rake,
            'net' => $net,
            'prizes' => array_map(fn ($s) => ['rank' => $s['rank'], 'amount' => round($net * $s['percent'], 8)], $this->payoutSplit($size)),
        ];
    }

    /** Preguntas por partida. */
    public function questions() : int
    {
        return max(1, (int) $this->settings->all()['questions']);
    }

    public function rakePercent() : float
    {
        return max(0.0, min(30.0, (float) $this->settings->all()['rake_percent']));
    }

    /** Segundos por pregunta. */
    public function secondsPerQuestion() : int
    {
        return max(5, (int) $this->settings->all()['seconds_per_question']);
    }

    /** @return array<int, int> */
    public function sizes() : array
    {
        $sizes = array_values(array_unique(array_filter(array_map('intval', (array) $this->settings->all()['sizes']), fn ($s) => $s >= 2 && $s <= 50)));
        sort($sizes);

        return $sizes;
    }
}
