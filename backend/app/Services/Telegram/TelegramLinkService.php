<?php

namespace App\Services\Telegram;

use App\Models\TelegramLink;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Vincula un usuario con su chat de Telegram mediante un código de un solo uso. */
class TelegramLinkService
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /** Consume el código y guarda el chat. Devuelve el usuario vinculado o null si el código no sirve. */
    public function claim(string $code, string $chatId, ?string $telegramUsername) : ?User
    {
        $code = Str::upper(trim($code));
        $userId = Cache::pull($this->key($code));
        if (! $userId) {
            return null;
        }

        $user = User::find($userId);
        if (! $user) {
            return null;
        }

        // Un chat pertenece a un solo usuario.
        TelegramLink::where('chat_id', $chatId)->where('user_id', '!=', $user->id)->delete();
        TelegramLink::updateOrCreate(['user_id' => $user->id], [
            'chat_id' => $chatId,
            'telegram_username' => $telegramUsername ? Str::limit($telegramUsername, 64, '') : null,
            'enabled' => true,
            'blocked_at' => null,
            'linked_at' => now(),
        ]);

        return $user;
    }

    /** @return array{code: string, deep_link: string, expires_in: int} */
    public function createCode(User $user, string $botUsername) : array
    {
        $ttl = (int) config('telegram.link_code_ttl_minutes', 10) * 60;
        $code = '';
        for ($i = 0; $i < 10; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        Cache::put($this->key($code), (string) $user->id, $ttl);

        return ['code' => $code, 'deep_link' => "https://t.me/{$botUsername}?start={$code}", 'expires_in' => $ttl];
    }

    private function key(string $code) : string
    {
        return 'telegram:link:' . $code;
    }
}
