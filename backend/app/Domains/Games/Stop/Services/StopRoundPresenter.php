<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use Carbon\CarbonInterface;

/** Datos de una ronda de Stop para el cliente (letra, categorías y tiempos del servidor en milisegundos). */
final class StopRoundPresenter
{
    public function ms(CarbonInterface $time) : int
    {
        return (int) round($time->getPreciseTimestamp(3));
    }

    public function roomLocale(StopRound $round) : string
    {
        return (string) StopRoom::query()
            ->whereIn('id', StopGame::query()->where('id', $round->game_id)->select('room_id'))
            ->value('locale') ?: 'en';
    }

    /** @return array<string, mixed> */
    public function round(StopRound $round, ?string $locale = null) : array
    {
        $spanish = ($locale ?? $this->roomLocale($round)) === 'es';
        $cats = StopCategory::query()->whereIn('id', $round->category_ids)->get(['id', 'name', 'name_es'])->keyBy('id');

        return [
            'id' => (string) $round->id,
            'number' => $round->number,
            'letter' => $round->letter,
            'status' => $round->status,
            'categories' => array_map(fn ($id) => ['id' => (string) $id, 'name' => ($spanish ? ($cats[$id]->name_es ?? null) : null) ?? $cats[$id]->name ?? '', 'name_es' => $cats[$id]->name_es ?? null], $round->category_ids),
            'started_at_ms' => $this->ms($round->started_at),
            'stop_allowed_at_ms' => $this->ms($round->started_at->copy()->addSeconds((int) config('stop.min_seconds_before_stop'))),
            'ends_at_ms' => $this->ms($round->ends_at),
            'grace_ends_at_ms' => $round->grace_ends_at ? $this->ms($round->grace_ends_at) : null,
        ];
    }
}
