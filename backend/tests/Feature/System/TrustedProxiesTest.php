<?php

namespace Tests\Feature\System;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Los límites por IP solo sirven si $request->ip() es la del cliente. Detrás
 * de Traefik/Cloudflare eso exige confiar en X-Forwarded-For únicamente
 * cuando viene de un proxy declarado (config/proxies.php).
 */
class TrustedProxiesTest extends TestCase
{
    public function test_a_spoofed_header_from_the_internet_is_still_ignored() : void
    {
        config(['proxies.extra' => ['172.18.0.0/16']]);

        $this->assertSame('198.51.100.9', $this->clientIpAs('198.51.100.9', '203.0.113.50'));
    }

    public function test_cloudflare_edge_is_trusted() : void
    {
        $this->assertSame('203.0.113.50', $this->clientIpAs('173.245.48.10', '203.0.113.50'));
    }

    public function test_forwarded_for_is_honored_from_a_declared_internal_proxy() : void
    {
        config(['proxies.extra' => ['172.18.0.0/16']]);

        $this->assertSame('203.0.113.50', $this->clientIpAs('172.18.0.5', '203.0.113.50'));
    }

    public function test_forwarded_for_is_ignored_from_an_undeclared_peer() : void
    {
        $this->assertSame('172.18.0.5', $this->clientIpAs('172.18.0.5', '203.0.113.50'));
    }

    private function clientIpAs(string $peer, string $forwardedFor) : string
    {
        Route::middleware('web')->get('/__client-ip', fn (\Illuminate\Http\Request $request) => $request->ip());

        return $this->withServerVariables(['REMOTE_ADDR' => $peer, 'HTTP_X_FORWARDED_FOR' => $forwardedFor])
            ->get('/__client-ip')
            ->getContent();
    }
}
