<?php

namespace App\Console\Commands;

use App\Domains\Games\Stop\Models\StopIntegritySignal;
use App\Domains\Games\Stop\Services\StopIntegrityService;
use App\Models\User;
use Illuminate\Console\Command;

/** Señales de posible trampa en Stop, agrupadas por jugador. Son indicios para revisar a mano: no sancionan nada. */
class StopSignalsCommand extends Command
{
    protected $description = 'Señales de posible trampa en Stop (indicios para revisión humana)';
    protected $signature = 'stop:signals {--days=14 : Ventana en días} {--min=2 : Partidas distintas mínimas con señal para listar al jugador}';

    public function handle() : int
    {
        $since = now()->subDays(max(1, (int) $this->option('days')));
        $rows = StopIntegritySignal::query()->where('created_at', '>=', $since)->get();

        $byUser = $rows->groupBy(fn ($s) => (string) $s->user_id)->filter(fn ($g) => $g->pluck('game_id')->unique()->count() >= (int) $this->option('min'));
        if ($byUser->isEmpty()) {
            $this->info('Sin jugadores con señales repetidas en la ventana.');

            return self::SUCCESS;
        }

        $names = User::query()->whereIn('id', $byUser->keys()->merge($rows->pluck('other_user_id')->filter())->unique())->pluck('username', 'id');
        $this->table(['Jugador', 'Partidas', 'Respuestas instantáneas', 'Palabras compartidas', 'Con'], $byUser->map(function($group, $userId) use ($names) {
            $shared = $group->where('type', StopIntegrityService::SHARED);

            return [
                $names[$userId] ?? $userId,
                $group->pluck('game_id')->unique()->count(),
                $group->where('type', StopIntegrityService::INSTANT)->count(),
                $shared->sum('count'),
                $shared->pluck('other_user_id')->unique()->map(fn ($id) => $names[(string) $id] ?? $id)->implode(', ') ?: '—',
            ];
        })->sortByDesc(fn ($r) => $r[1])->values()->all());
        $this->comment('Son indicios, no pruebas: un jugador muy rápido o dos amigos que piensan igual también los producen.');

        return self::SUCCESS;
    }
}
