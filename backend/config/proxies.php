<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Proxies de confianza adicionales
    |--------------------------------------------------------------------------
    |
    | App\Http\Middleware\TrustProxies ya confía en los rangos de Cloudflare.
    | Pero el par que ve PHP en producción es el proxy interno (Traefik/nginx
    | en la red de Docker), no Cloudflare: sin añadirlo aquí, X-Forwarded-For
    | se ignora y $request->ip() es la IP del contenedor para todos los
    | clientes. Lista separada por comas de IPs o CIDR (p. ej. 172.16.0.0/12).
    |
    | Solo añade rangos que NO sean alcanzables desde internet: confiar en un
    | rango público permite falsificar la IP de cliente.
    |
    */
    'extra' => array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES_EXTRA', ''))))),
];
