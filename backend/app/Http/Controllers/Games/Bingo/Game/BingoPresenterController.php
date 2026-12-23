<?php

namespace App\Http\Controllers\Games\Bingo\Game;

use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Services\Game\BingoPresenterService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Consola del presentador de una sala de bingo en vivo (draw_pacing = HOST).
 * La autorización (anfitrión de la sala o admin) vive en BingoPresenterService.
 */
class BingoPresenterController extends Controller
{
    public function __construct(private readonly BingoPresenterService $presenter)
    {
    }

    public function announce(Request $request, BingoRoom $room) : JsonResponse
    {
        $data = $request->validate(['message' => ['required', 'string', 'max:140']]);

        return $this->handleServiceJson(fn () => ['state' => $this->presenter->announce($request->user(), $room, $data['message'])]);
    }

    public function console(Request $request, BingoRoom $room) : Response
    {
        abort_unless($this->presenter->canPresent($request->user(), $room), 403);

        $room->loadMissing('config');

        return Inertia::render('Games/Bingo/Presenter/Console', [
            'room' => [
                'id' => $room->hashed_id,
                'name' => (string) $room->uuid_code,
                'variant' => $room->config?->game_variant ?? 'BINGO_75',
                'host_paced' => $this->presenter->isHostPaced($room),
                'stream_url' => $room->config?->live_stream_url,
            ],
            'state' => $this->presenter->state($room),
        ]);
    }

    public function next(Request $request, BingoRoom $room) : JsonResponse
    {
        $data = $request->validate(['chip' => ['nullable', 'integer', 'min:1', 'max:90']]);

        return $this->handleServiceJson(fn () => ['state' => $this->presenter->requestNext($request->user(), $room, isset($data['chip']) ? (int) $data['chip'] : null)]);
    }

    public function undo(Request $request, BingoRoom $room) : JsonResponse
    {
        return $this->handleServiceJson(fn () => ['state' => $this->presenter->requestUndo($request->user(), $room)]);
    }

    public function pause(Request $request, BingoRoom $room) : JsonResponse
    {
        return $this->handleServiceJson(fn () => ['state' => $this->presenter->pause($request->user(), $room)]);
    }

    public function resume(Request $request, BingoRoom $room) : JsonResponse
    {
        return $this->handleServiceJson(fn () => ['state' => $this->presenter->resume($request->user(), $room)]);
    }

    public function stream(Request $request, BingoRoom $room) : JsonResponse
    {
        $data = $request->validate(['url' => ['nullable', 'string', 'max:255']]);

        return $this->handleServiceJson(fn () => ['state' => $this->presenter->setStream($request->user(), $room, $data['url'] ?? null)]);
    }

    public function state(Request $request, BingoRoom $room) : JsonResponse
    {
        abort_unless($this->presenter->canPresent($request->user(), $room), 403);

        return response()->json(['success' => true, 'state' => $this->presenter->state($room)]);
    }
}
