<?php

namespace Tests\Feature\Platform;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** PWA mínima: el manifest es válido, sus íconos existen con el tamaño que declaran y las páginas lo enlazan. */
class PwaTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_manifest_is_installable_and_its_icons_exist_with_the_declared_size() : void
    {
        $manifest = json_decode((string) file_get_contents(public_path('manifest.webmanifest')), true, 512, JSON_THROW_ON_ERROR);

        foreach (['name', 'short_name', 'start_url', 'scope', 'display', 'background_color', 'theme_color'] as $key) {
            $this->assertNotEmpty($manifest[$key] ?? null, $key);
        }
        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame('/', $manifest['start_url']);

        $purposes = [];
        foreach ($manifest['icons'] as $icon) {
            $file = public_path(ltrim($icon['src'], '/'));
            $this->assertFileExists($file);
            [$w, $h] = getimagesize($file);
            $this->assertSame($icon['sizes'], "{$w}x{$h}", $icon['src']);
            $purposes[$icon['sizes'] . ':' . $icon['purpose']] = true;
        }
        // Chrome exige 192 y 512; el maskable evita el marco blanco en Android.
        $this->assertArrayHasKey('192x192:any', $purposes);
        $this->assertArrayHasKey('512x512:any', $purposes);
        $this->assertArrayHasKey('512x512:maskable', $purposes);
        $this->assertFileExists(public_path('img/pwa/apple-touch-icon.png'));
        $this->assertFileExists(public_path('offline.html'));
    }

    #[Test]
    public function the_public_pages_link_the_manifest_and_the_theme_color() : void
    {
        $html = $this->get(route('login'))->assertOk()->getContent();

        $this->assertStringContainsString('rel="manifest"', $html);
        $this->assertStringContainsString('manifest.webmanifest', $html);
        $this->assertStringContainsString('name="theme-color"', $html);
        $this->assertStringContainsString('apple-touch-icon', $html);
    }

    #[Test]
    public function the_service_worker_never_caches_pages_or_user_data() : void
    {
        $sw = (string) file_get_contents(public_path('sw.js'));

        // Lista blanca de lo que se guarda: solo estáticos públicos. Si alguien añade rutas de la app aquí, esta prueba avisa.
        $this->assertStringContainsString("['/build/assets/']", $sw);
        $this->assertStringContainsString("['/img/', '/css/', '/js/', '/template/', '/sounds/']", $sw);
        $this->assertStringNotContainsString("'/trivia", $sw);
        $this->assertStringNotContainsString("'/stop", $sw);
        $this->assertStringNotContainsString("'/wallet", $sw);
    }
}
