<?php

namespace App\Console\Commands;

use App\Domains\Games\Trivia\Models\TriviaIntegritySignal;
use App\Domains\Games\Trivia\Services\TriviaIntegrityService;
use App\Models\User;
use Illuminate\Console\Command;

/** Señales de posible trampa en Trivia, agrupadas por jugador. Son indicios para revisar a mano: no sancionan nada. */
class TriviaSignalsCommand extends Command
{
    protected $description = 'Señales de posible trampa en Trivia (indicios para revisión humana)';
    protected $signature = 'trivia:signals {--days=14 : Ventana en días} {--min=2 : Partidas distintas mínimas con señal para listar al jugador}';

    public function handle() : int
    {
        $since = now()->subDays(max(1, (int) $this->option('days')));
        $rows = TriviaIntegritySignal::query()->where('created_at', '>=', $since)->get();

        $byUser = $rows->groupBy(fn ($s) => (string) $s->user_id)->filter(fn ($g) => $g->pluck('game_id')->unique()->count() >= (int) $this->option('min'));
        if ($byUser->isEmpty()) {
            $this->info('Sin jugadores con señales repetidas en la ventana.');

            return self::SUCCESS;
        }

        $names = User::query()->whereIn('id', $byUser->keys()->merge($rows->pluck('other_user_id')->filter())->unique())->pluck('username', 'id');
        $this->table(['Jugador', 'Partidas', 'Tiempos uniformes', 'Perfecto y veloz', 'Errores iguales', 'Misma red', 'Fuera de la pestaña', 'Con'], $byUser->map(function($group, $userId) use ($names) {
            $count = fn (string $type) => $group->where('type', $type)->count();

            return [
                $names[$userId] ?? $userId,
                $group->pluck('game_id')->unique()->count(),
                $count(TriviaIntegrityService::UNIFORM_TIMING),
                $count(TriviaIntegrityService::FAST_PERFECT),
                $count(TriviaIntegrityService::SHARED_WRONG),
                $count(TriviaIntegrityService::SHARED_NETWORK),
                $count(TriviaIntegrityService::TAB_AWAY),
                $group->pluck('other_user_id')->filter()->unique()->map(fn ($id) => $names[(string) $id] ?? $id)->implode(', ') ?: '—',
            ];
        })->sortByDesc(fn ($r) => $r[1])->values()->all());
        $this->comment('Son indicios, no pruebas: un jugador muy rápido, dos amigos que piensan igual o una casa compartida también los producen.');

        return self::SUCCESS;
    }
}
