<?php

namespace Tests\Feature\Platform;

use PHPUnit\Framework\TestCase;

/**
 * El CSS para móvil es un archivo aparte (`resources/css/global/mobile.css`). Vite solo compila los CSS que figuran en
 * `vite.config.ts`: si se añade la etiqueta @vite sin registrarlo allí, TODAS las páginas de jugador responden 500
 * («Unable to locate file in Vite manifest») — ya pasó al armarlo.
 */
class MobileStylesTest extends TestCase
{
    public function test_el_css_movil_esta_registrado_en_vite_y_cargado_en_la_plantilla() : void
    {
        $root = dirname(__DIR__, 3);

        $this->assertFileExists($root . '/resources/css/global/mobile.css');
        $this->assertStringContainsString('resources/css/global/mobile.css', (string) file_get_contents($root . '/vite.config.ts'));
        $this->assertStringContainsString(
            'resources/css/global/mobile.css',
            (string) file_get_contents($root . '/resources/views/components/template/head.blade.php'),
        );
    }

    public function test_los_ajustes_solo_aplican_en_pantallas_pequenas() : void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/css/global/mobile.css');

        // Todo el archivo (salvo comentarios) debe estar dentro de la media query: el escritorio no cambia.
        $sinComentarios = trim((string) preg_replace('#/\*.*?\*/#s', '', $css));
        $this->assertStringStartsWith('@media (max-width: 767.98px)', $sinComentarios);
        $this->assertSame(1, substr_count($sinComentarios, '@media'));
    }
}
