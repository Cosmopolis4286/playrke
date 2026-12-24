<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Stop;

use App\Domains\Games\Stop\Services\StopBalanceReport;
use App\Domains\Games\Stop\Services\StopHealth;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Métricas de Stop para administración: el informe de balance (ritmo, calidad de las respuestas, diccionario,
 * invitaciones, abandonos) y la salud en vivo. Son las mismas consultas que `stop:report` y `stop:health`, sin datos
 * personales: solo recuentos, tasas y palabras. El informe recorre las respuestas de la ventana, así que se guarda
 * un minuto; la salud se calcula siempre al momento.
 */
final class StopMetricsController extends Controller
{
    /** Ventanas en días que ofrece la pantalla (0 = todo el historial). */
    public const WINDOWS = [7, 30, 90, 0];
    private const CACHE_SECONDS = 60;
    private const DEFAULT_DAYS = 30;

    public function __construct(private readonly StopBalanceReport $reports, private readonly StopHealth $health)
    {
    }

    public function data(Request $request) : JsonResponse
    {
        $data = $request->validate(['days' => ['nullable', 'integer', Rule::in(self::WINDOWS)]]);

        return response()->json(['success' => true] + $this->payload((int) ($data['days'] ?? self::DEFAULT_DAYS)));
    }

    /** Pantalla; los datos de la ventana por defecto viajan ya en la página. */
    public function page() : Response
    {
        return Inertia::render('Games/Stop/Admin/Metrics', [
            'uiLocale' => app()->getLocale(),
            'windows' => self::WINDOWS,
            'days' => self::DEFAULT_DAYS,
            'metrics' => $this->payload(self::DEFAULT_DAYS),
        ]);
    }

    /** @return array{days: int, report: array<string, mixed>, health: array<string, mixed>, generated_at: string} */
    private function payload(int $days) : array
    {
        $report = Cache::remember("stop:metrics:report:{$days}", self::CACHE_SECONDS, fn () => $this->reports->generate($days > 0 ? now()->subDays($days) : null));

        return ['days' => $days, 'report' => $report, 'health' => $this->health->snapshot(), 'generated_at' => now()->toIso8601String()];
    }
}
