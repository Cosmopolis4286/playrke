<?php

namespace App\Http\Controllers\Telegram;

use App\Http\Controllers\Controller;
use App\Models\TelegramLink;
use App\Services\Telegram\TelegramLinkService;
use App\Services\Telegram\TelegramService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** El usuario conecta, activa/desactiva y desconecta su Telegram desde Preferencias. */
final class TelegramLinkController extends Controller
{
    public function __construct(private readonly TelegramService $telegram, private readonly TelegramLinkService $links)
    {
    }

    /** DELETE /notifications/telegram */
    public function destroy(Request $request) : JsonResponse
    {
        TelegramLink::where('user_id', $request->user()->id)->delete();

        return $this->status($request);
    }

    /** POST /notifications/telegram/link — código de un solo uso y enlace al bot. */
    public function link(Request $request) : JsonResponse
    {
        if (! $this->telegram->configured()) {
            return response()->json(['success' => false, 'message' => 'Telegram no está disponible por ahora.'], 503);
        }

        return response()->json(['success' => true] + $this->links->createCode($request->user(), (string) $this->telegram->botUsername()));
    }

    /** GET /notifications/telegram */
    public function status(Request $request) : JsonResponse
    {
        $link = TelegramLink::where('user_id', $request->user()->id)->first();

        return response()->json([
            'available' => $this->telegram->configured(),
            'bot_username' => $this->telegram->botUsername(),
            'linked' => $link !== null,
            'enabled' => (bool) $link?->enabled,
            'blocked' => (bool) $link?->blocked_at,
            'telegram_username' => $link?->telegram_username,
            'linked_at' => $link?->linked_at?->toIso8601String(),
        ]);
    }

    /** PUT /notifications/telegram — activar o pausar los avisos sin desvincular. */
    public function toggle(Request $request) : JsonResponse
    {
        $data = $request->validate(['enabled' => 'required|boolean']);
        $link = TelegramLink::where('user_id', $request->user()->id)->first();

        if (! $link) {
            return response()->json(['success' => false, 'message' => 'Conecta primero tu Telegram.'], 404);
        }

        $link->update(['enabled' => $data['enabled']]);

        return $this->status($request);
    }
}
