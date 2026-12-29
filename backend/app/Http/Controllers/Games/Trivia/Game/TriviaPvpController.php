<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Trivia\Game;

use App\Domains\Games\Trivia\Services\TriviaIntegrityService;
use App\Domains\Games\Trivia\Services\TriviaPvpOptions;
use App\Domains\Games\Trivia\Services\TriviaPvpQueue;
use App\Http\Controllers\Controller;
use App\Jobs\Games\Trivia\TriviaPvpMatchJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Trivia PvP (partida rápida): pantalla de búsqueda, buscar mesa, cancelar y consultar el estado. */
final class TriviaPvpController extends Controller
{
    /** Reintentos del emparejamiento mientras el jugador espera (segundos): la ventana de rating se amplía con la espera. */
    private const RETRY_DELAYS = [10, 20, 30, 45];

    public function cancel(Request $request, TriviaPvpQueue $queue) : JsonResponse
    {
        $queue->cancel((string) $request->user()->id);

        return response()->json(['success' => true]);
    }

    public function challenge(Request $request, TriviaPvpQueue $queue) : JsonResponse
    {
        $data = $request->validate([
            'currency_id' => ['required', 'string', 'max:20'],
            'entry' => ['required', 'numeric', 'gt:0'],
            'size' => ['required', 'integer', 'min:2', 'max:50'],
            'client_id' => ['nullable', 'string', 'max:64'],
        ]);

        $result = $queue->createChallenge(
            (string) $request->user()->id,
            $data['currency_id'],
            (float) $data['entry'],
            (int) $data['size'],
            TriviaIntegrityService::networkHash($request->ip()),
            $data['client_id'] ?? null,
        );

        return $this->challengeResponse($request, $queue, $result);
    }

    public function joinChallenge(Request $request, TriviaPvpQueue $queue) : JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'min:4', 'max:8'],
            'client_id' => ['nullable', 'string', 'max:64'],
        ]);

        $result = $queue->joinChallenge(
            (string) $request->user()->id,
            $data['code'],
            TriviaIntegrityService::networkHash($request->ip()),
            $data['client_id'] ?? null,
        );

        return $this->challengeResponse($request, $queue, $result);
    }

    public function queue(Request $request, TriviaPvpQueue $queue) : JsonResponse
    {
        $data = $request->validate([
            'currency_id' => ['required', 'string', 'max:20'],
            'entry' => ['required', 'numeric', 'gt:0'],
            'size' => ['required', 'integer', 'min:2', 'max:50'],
            'client_id' => ['nullable', 'string', 'max:64'],
        ]);

        $result = $queue->enqueue(
            (string) $request->user()->id,
            $data['currency_id'],
            (float) $data['entry'],
            (int) $data['size'],
            TriviaIntegrityService::networkHash($request->ip()),
            $data['client_id'] ?? null,
        );

        if (! $result['ok']) {
            return response()->json(['success' => false, 'code' => $result['code'], 'message' => $result['message']], $result['code'] === 'disabled' ? 403 : 422);
        }

        $args = [$data['currency_id'], (string) (float) $data['entry'], (int) $data['size']];
        TriviaPvpMatchJob::dispatch(...$args);
        foreach (self::RETRY_DELAYS as $seconds) {
            TriviaPvpMatchJob::dispatch(...$args)->delay(now()->addSeconds($seconds));
        }

        return response()->json(['success' => true, 'status' => $queue->statusFor((string) $request->user()->id)]);
    }

    public function show(Request $request, TriviaPvpOptions $options, TriviaPvpQueue $queue) : Response
    {
        return Inertia::render('Games/Trivia/Pvp', [
            'pvp' => [
                'enabled' => $options->enabled(),
                'currencies' => $options->enabled() ? $options->currencies() : [],
                'sizes' => $options->sizes(),
                'rake_percent' => $options->rakePercent(),
                'payouts' => collect($options->sizes())->mapWithKeys(fn (int $s) => [$s => $options->payoutSplit($s)])->all(),
                'search_timeout' => (int) config('trivia.pvp.search_timeout_seconds', 60),
                'status' => $queue->statusFor((string) $request->user()->id),
            ],
        ]);
    }

    public function status(Request $request, TriviaPvpQueue $queue) : JsonResponse
    {
        return response()->json(['status' => $queue->statusFor((string) $request->user()->id)]);
    }

    /** @param array<string, mixed> $result */
    private function challengeResponse(Request $request, TriviaPvpQueue $queue, array $result) : JsonResponse
    {
        if (! $result['ok']) {
            return response()->json(['success' => false, 'code' => $result['code'], 'message' => $result['message']], $result['code'] === 'disabled' ? 403 : 422);
        }

        // Si con este jugador ya están todos, la mesa se arma de inmediato.
        TriviaPvpMatchJob::dispatch('', '0', 0, $result['code']);

        return response()->json(['success' => true, 'status' => $queue->statusFor((string) $request->user()->id)]);
    }
}
