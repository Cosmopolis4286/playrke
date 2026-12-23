<?php

namespace App\Services\Telegram;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** Cliente mínimo de la Bot API de Telegram. Nunca registra el token ni la URL con el token. */
class TelegramService
{
    public const BLOCKED = 'blocked';
    public const FAILED = 'failed';
    public const SENT = 'sent';

    public function botUsername() : ?string
    {
        return config('telegram.bot_username') ?: null;
    }

    public function configured() : bool
    {
        return filled(config('telegram.bot_token')) && filled(config('telegram.bot_username'));
    }

    /**
     * Envía un mensaje. Devuelve SENT | BLOCKED (el usuario bloqueó el bot o el chat ya no existe: no reintentar)
     * | FAILED (error definitivo). Lanza RuntimeException ante un fallo temporal (red, 429, 5xx) para reintentar.
     */
    public function send(string $chatId, string $text, ?string $url = null, string $buttonText = 'Abrir') : string
    {
        $payload = ['chat_id' => $chatId, 'text' => $text, 'parse_mode' => 'HTML', 'disable_web_page_preview' => true];

        // Telegram rechaza botones con URL que no sea https pública (p. ej. localhost).
        if ($url !== null && str_starts_with($url, 'https://')) {
            $payload['reply_markup'] = ['inline_keyboard' => [[['text' => $buttonText, 'url' => $url]]]];
        }

        return $this->call('sendMessage', $payload);
    }

    /** Registra la URL del webhook con su secreto. */
    public function setWebhook(string $url, string $secret) : bool
    {
        return $this->call('setWebhook', ['url' => $url, 'secret_token' => $secret, 'allowed_updates' => ['message']]) === self::SENT;
    }

    private function call(string $method, array $payload) : string
    {
        $token = (string) config('telegram.bot_token');
        if ($token === '') {
            return self::FAILED;
        }

        try {
            $response = Http::timeout(10)->asJson()->post("https://api.telegram.org/bot{$token}/{$method}", $payload);
        } catch (ConnectionException) {
            throw new RuntimeException('Telegram no respondió.');
        }

        if ($response->successful()) {
            return self::SENT;
        }

        $status = $response->status();
        if ($status === 429 || $status >= 500) {
            throw new RuntimeException("Telegram respondió {$status}.");
        }

        // 403: el usuario bloqueó el bot. 400 "chat not found": borró la conversación.
        if ($status === 403 || ($status === 400 && str_contains((string) $response->json('description'), 'chat not found'))) {
            return self::BLOCKED;
        }

        Log::warning('[Telegram] Envío rechazado', ['method' => $method, 'status' => $status, 'description' => $response->json('description')]);

        return self::FAILED;
    }
}
