<?php

namespace App\Services\Push;

use App\Models\PushSubscription;
use Illuminate\Support\Collection;

/** Envío Web Push (VAPID). Interfaz para poder sustituirla en las pruebas sin salir a la red. */
interface WebPushGateway
{
    public function configured() : bool;

    /**
     * @param  Collection<int, PushSubscription>  $subscriptions
     * @return array<int, array{ok: bool, expired: bool, reason: ?string}> resultado por id de suscripción
     */
    public function send(Collection $subscriptions, array $payload) : array;
}
