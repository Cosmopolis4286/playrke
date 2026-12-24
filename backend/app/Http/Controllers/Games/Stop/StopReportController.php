<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Stop;

use App\Domains\Games\Stop\Services\StopAnswerReportService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** Reporte de respuestas de otros jugadores durante la revisión de una ronda. */
final class StopReportController extends Controller
{
    public function __construct(private readonly StopAnswerReportService $reports)
    {
    }

    public function store(Request $request, string $answerId) : JsonResponse
    {
        $data = $request->validate(['reason' => ['required', Rule::in(StopAnswerReportService::REASONS)]]);

        return response()->json(['success' => true] + $this->reports->report($answerId, (string) Auth::id(), $data['reason']));
    }
}
