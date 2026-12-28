<?php

declare(strict_types=1);

namespace App\Services\Games;

use App\Models\DailyMission;
use App\Models\User;
use App\Models\UserDailyMissionProgress;
use App\Models\XpTransaction;
use App\Services\NotificationService;
use App\Services\User\UserLevelService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Misiones diarias — ver progreso/estrategia-producto-plan.md, Fase 6.
 *
 * No reutiliza Achievement/AchievementService: esos son logros de una sola
 * vez para siempre (whereDoesntHave('users', ...)), incompatibles con algo
 * que se reinicia cada día. Sí reutiliza el mismo punto de enganche
 * (GameCompletionService::reportParticipation(), llamado por Bingo/Trivia
 * al terminar una partida) y el mismo servicio de XP (UserLevelService).
 */
final class DailyMissionService
{
    public function __construct(
        private readonly UserLevelService $userLevelService,
        private readonly NotificationService $notificationService,
    ) {
    }

    /**
     * Registra el avance del día para todas las misiones activas cuyo
     * requisito coincida con esta partida (games_played siempre;
     * games_won solo si $won). Otorga XP y marca completed_at la primera
     * vez que una misión alcanza su target — llamadas posteriores en el
     * mismo día no vuelven a otorgar XP (progress ya no avanza más allá
     * del target).
     */
    public function recordParticipation(User $user, bool $won) : void
    {
        $today = now()->toDateString();

        $requirementTypes = [DailyMission::REQUIREMENT_GAMES_PLAYED];
        if ($won) {
            $requirementTypes[] = DailyMission::REQUIREMENT_GAMES_WON;
        }

        $missions = DailyMission::activeCached()->whereIn('requirement_type', $requirementTypes);

        // Cada misión se cuenta de forma aislada: un fallo en una no deja sin contar a las demás
        // (antes la excepción cortaba el bucle y ese progreso se perdía para siempre).
        foreach ($missions as $mission) {
            try {
                $this->incrementMission($user, $mission, $today);
            } catch (Throwable $e) {
                Log::warning('DailyMissionService: fallo al contar una misión.', [
                    'user_id' => $user->id,
                    'mission_code' => $mission->code,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Estado de todas las misiones activas para el usuario, en el día de
     * hoy — incluye las que todavía no tienen fila de progreso (progress=0).
     *
     * @return Collection<int, array{mission: DailyMission, progress: int, target: int, completed: bool}>
     */
    public function todayStatus(User $user) : Collection
    {
        $today = now()->toDateString();

        $missions = DailyMission::activeCached();

        $progressByMission = UserDailyMissionProgress::where('user_id', $user->id)
            ->where('date', $today)
            ->get()
            ->keyBy('daily_mission_id');

        return $missions->map(function(DailyMission $mission) use ($progressByMission) {
            $row = $progressByMission->get($mission->id);

            return [
                'mission' => $mission,
                'progress' => $row->progress ?? 0,
                'target' => $mission->target,
                'completed' => $row?->isCompleted() ?? false,
            ];
        });
    }

    /** Id de la fila de progreso del día; si otra petición la crea a la vez, usa la suya. */
    private function ensureProgressRow(User $user, DailyMission $mission, string $today) : string
    {
        $find = fn () => UserDailyMissionProgress::where('user_id', $user->id)
            ->where('daily_mission_id', $mission->id)
            ->where('date', $today)
            ->value('id');

        if ($id = $find()) {
            return (string) $id;
        }

        try {
            return (string) UserDailyMissionProgress::create([
                'user_id' => $user->id,
                'daily_mission_id' => $mission->id,
                'date' => $today,
                'progress' => 0,
            ])->id;
        } catch (UniqueConstraintViolationException) {
            return (string) $find();
        }
    }

    private function incrementMission(User $user, DailyMission $mission, string $today) : void
    {
        // La fila se garantiza ANTES de bloquearla: bloquear una fila inexistente toma un gap lock y dos partidas
        // que terminan a la vez chocaban (deadlock o índice único) y se perdía el progreso.
        $rowId = $this->ensureProgressRow($user, $mission, $today);

        $justCompleted = DB::transaction(function() use ($rowId, $mission, $user) {
            $progressRow = UserDailyMissionProgress::where('id', $rowId)->lockForUpdate()->first();

            if ($progressRow->isCompleted()) {
                return false; // ya se completó hoy, no sigue sumando
            }

            $newProgress = $progressRow->progress + 1;
            $justCompleted = $newProgress >= $mission->target;

            $progressRow->update([
                'progress' => min($newProgress, $mission->target),
                'completed_at' => $justCompleted ? now() : null,
            ]);

            if ($justCompleted && $mission->xp_reward > 0) {
                $this->userLevelService->addXpToUser(
                    $user,
                    $mission->xp_reward,
                    "Misión diaria completada: {$mission->name}",
                    XpTransaction::SOURCE_MISSION,
                );
            }

            return $justCompleted;
        }, 3); // 3 intentos ante deadlock

        // Notificación FUERA de la transacción (mismo criterio que
        // RegisteredUserController): un fallo notificando no debe revertir
        // el progreso/XP ya guardado.
        if ($justCompleted) {
            try {
                $this->notificationService->createMissionCompletedNotification(
                    (string) $user->id,
                    $mission->code,
                    $mission->name,
                    $mission->xp_reward,
                );
            } catch (Throwable $e) {
                Log::warning('DailyMissionService: fallo al notificar misión completada.', [
                    'user_id' => $user->id,
                    'mission_code' => $mission->code,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
