<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Stop;

use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Services\StopInvitationService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Invitaciones directas de Stop: el anfitrión invita; el invitado las lista, acepta o rechaza. */
final class StopInvitationController extends Controller
{
    public function __construct(private readonly StopInvitationService $invitations)
    {
    }

    public function accept(string $invitationId) : JsonResponse
    {
        $game = $this->invitations->accept($invitationId, (string) Auth::id());

        return response()->json(['success' => true, 'game_id' => (string) $game->id]);
    }

    public function decline(string $invitationId) : JsonResponse
    {
        $this->invitations->decline($invitationId, (string) Auth::id());

        return response()->json(['success' => true]);
    }

    public function index() : JsonResponse
    {
        return response()->json(['success' => true, 'invitations' => $this->invitations->pendingFor((string) Auth::id())]);
    }

    public function store(Request $request, string $gameId) : JsonResponse
    {
        $data = $request->validate(['username' => ['required', 'string', 'max:30']]);
        $game = StopGame::query()->findOrFail($gameId);

        $this->invitations->invite($game, (string) Auth::id(), $data['username']);

        return response()->json(['success' => true]);
    }
}
