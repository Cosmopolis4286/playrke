<?php

namespace App\Http\Controllers\Telegram;

use App\Http\Controllers\Controller;
use App\Models\TelegramLink;
use App\Services\Telegram\TelegramLinkService;
use App\Services\Telegram\TelegramService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Recibe los mensajes que los usuarios le escriben al bot: /start <código>, /stop y /resume. */
final class TelegramWebhookController extends Controller
{
    public function __construct(private readonly TelegramService $telegram, private readonly TelegramLinkService $links)
    {
    }

    public function handle(Request $request) : JsonResponse
    {
        $secret = (string) config('telegram.webhook_secret');
        $received = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');

        if ($secret === '' || ! hash_equals($secret, $received)) {
            abort(403);
        }

        $message = $request->input('message');
        $chat = is_array($message) ? ($message['chat'] ?? []) : [];

        // Solo conversaciones privadas con el bot; nunca grupos.
        if (($chat['type'] ?? null) === 'private' && isset($chat['id'], $message['text']) && is_string($message['text'])) {
            try {
                $this->reply((string) $chat['id'], trim($message['text']), $message['from']['username'] ?? null);
            } catch (Throwable $e) {
                Log::warning('[Telegram] Error al responder en el webhook', ['error' => $e->getMessage()]);
            }
        }

        // Siempre 200: si no, Telegram reintenta el mismo mensaje.
        return response()->json(['ok' => true]);
    }

    private function reply(string $chatId, string $text, ?string $username) : void
    {
        $parts = preg_split('/\s+/', $text, 2) ?: [''];
        $command = strtolower(explode('@', $parts[0])[0]);
        $argument = $parts[1] ?? '';

        if ($command === '/start' && $argument !== '') {
            $user = $this->links->claim($argument, $chatId, $username);
            $this->say($chatId, $user
                ? '✅ ¡Listo! Tu cuenta quedó conectada. Te avisaré cuando tus salas estén por empezar. Escribe /stop para pausar los avisos.'
                : '⚠️ Ese código no es válido o ya venció. Genera uno nuevo desde Preferencias → Notificaciones en la plataforma.');

            return;
        }

        if ($command === '/stop' || $command === '/resume') {
            $link = TelegramLink::where('chat_id', $chatId)->first();
            if (! $link) {
                $this->say($chatId, 'Aún no tienes una cuenta conectada.');

                return;
            }

            $link->update(['enabled' => $command === '/resume', 'blocked_at' => null]);
            $this->say($chatId, $command === '/resume' ? '🔔 Avisos activados de nuevo.' : '🔕 Avisos pausados. Escribe /resume para volver a recibirlos.');

            return;
        }

        $this->say($chatId, TelegramLink::where('chat_id', $chatId)->exists()
            ? 'Tu cuenta ya está conectada. Comandos: /stop pausa los avisos, /resume los reactiva.'
            : 'Para conectar tu cuenta entra a Preferencias → Notificaciones en la plataforma y toca «Conectar Telegram».');
    }

    private function say(string $chatId, string $text) : void
    {
        $this->telegram->send($chatId, e($text));
    }
}
