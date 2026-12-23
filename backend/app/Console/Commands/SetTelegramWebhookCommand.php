<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramService;
use Illuminate\Console\Command;
use Throwable;

class SetTelegramWebhookCommand extends Command
{
    protected $description = 'Registra en Telegram la URL del webhook del bot (con su secreto)';
    protected $signature = 'telegram:set-webhook';

    public function handle(TelegramService $telegram) : int
    {
        $secret = (string) config('telegram.webhook_secret');
        if (! $telegram->configured() || $secret === '') {
            $this->error('Faltan TELEGRAM_BOT_TOKEN, TELEGRAM_BOT_USERNAME o TELEGRAM_WEBHOOK_SECRET en el entorno.');

            return self::FAILURE;
        }

        $url = rtrim((string) config('app.url'), '/') . '/telegram/webhook';
        if (! str_starts_with($url, 'https://')) {
            $this->error('Telegram exige HTTPS: revisa APP_URL.');

            return self::FAILURE;
        }

        try {
            $ok = $telegram->setWebhook($url, $secret);
        } catch (Throwable $e) {
            $this->error('Telegram no respondió: ' . $e->getMessage());

            return self::FAILURE;
        }

        $ok ? $this->info("Webhook registrado en {$url}") : $this->error('Telegram rechazó el webhook.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
