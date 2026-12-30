<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Trivia\Room;

use App\Domains\Games\Trivia\Services\TriviaPvpSettings;
use App\Http\Controllers\Controller;
use App\Models\Currency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Administración de Trivia PvP: entradas, tamaños de mesa, comisión, reparto y preguntas por partida. */
final class TriviaPvpAdminController extends Controller
{
    public function reset(Request $request, TriviaPvpSettings $settings) : JsonResponse
    {
        $settings->reset((string) $request->user()->id);

        return response()->json(['success' => true, 'settings' => $settings->all()]);
    }

    public function show(TriviaPvpSettings $settings) : Response
    {
        return Inertia::render('Games/Trivia/Admin/PvpSettings', [
            'title' => 'Configuración de Trivia PvP',
            'settings' => $settings->all(),
            'defaults' => $settings->defaults(),
            'has_overrides' => $settings->hasOverrides(),
            'currencies' => Currency::query()->where('status', 'ACTIVE')->orderBy('iso_code')->get(['iso_code', 'name', 'symbol'])
                ->map(fn ($c) => ['iso' => (string) $c->iso_code, 'name' => (string) $c->name, 'symbol' => (string) ($c->symbol ?? '')])->all(),
            'history' => $settings->history(),
            'max_rake_percent' => 30,
        ]);
    }

    public function update(Request $request, TriviaPvpSettings $settings) : JsonResponse
    {
        $errors = $settings->save($request->all(), (string) $request->user()->id);
        if ($errors !== []) {
            return response()->json(['success' => false, 'message' => 'Revisa los datos marcados.', 'errors' => $errors], 422);
        }

        return response()->json(['success' => true, 'settings' => $settings->all()]);
    }
}
