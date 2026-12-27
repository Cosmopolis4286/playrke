<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Stop;

use App\Domains\Games\Stop\Services\StopPlayerStatsService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/** Estadísticas propias y ranking de Stop. El ranking solo muestra el usuario (nunca nombre ni apellido reales). */
final class StopStatsController extends Controller
{
    public function __construct(private readonly StopPlayerStatsService $stats)
    {
    }

    public function show() : JsonResponse
    {
        $userId = (string) Auth::id();

        return response()->json([
            'success' => true,
            'me' => $this->stats->forUser($userId),
            'leaderboard' => $this->stats->leaderboard(),
            'me_id' => $userId,
            'min_games' => (int) config('stop.stats.min_games_for_ranking'),
        ]);
    }
}
