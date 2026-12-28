<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

/** Genera un par de claves VAPID. Se ejecuta una vez en el servidor; las claves van solo a .env.prod. */
class PushVapidCommand extends Command
{
    protected $description = 'Genera las claves VAPID para Web Push (copiar a .env.prod; no compartirlas)';
    protected $signature = 'push:vapid';

    public function handle() : int
    {
        $keys = VAPID::createVapidKeys();

        $this->line('Agrega estas dos líneas al .env.prod del servidor (NO las pegues en chats ni las subas al repositorio):');
        $this->newLine();
        $this->line('VAPID_PUBLIC_KEY=' . $keys['publicKey']);
        $this->line('VAPID_PRIVATE_KEY=' . $keys['privateKey']);
        $this->newLine();
        $this->comment('Si cambias las claves, los navegadores ya suscritos dejan de recibir avisos hasta que vuelvan a activarlo.');

        return self::SUCCESS;
    }
}
