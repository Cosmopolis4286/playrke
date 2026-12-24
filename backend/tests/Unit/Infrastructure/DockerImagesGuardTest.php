<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Guarda de las imágenes Docker: cada una de estas reglas corrige algo que rompía o frenaba en silencio
 * (límites de PHP que nunca se aplicaban, imagen de producción con Node y compilador, puertos de datos abiertos a la red).
 */
class DockerImagesGuardTest extends TestCase
{
    #[Test]
    public function development_composes_do_not_expose_databases_or_panels_to_the_network() : void
    {
        foreach (['docker-compose.hybrid.yml', 'docker-compose.dev.yml'] as $file) {
            $services = Yaml::parse($this->read($file))['services'];

            foreach (['mysql' => '3306', 'postgres' => '5432', 'redis' => '6379', 'mailpit' => '1025', 'traefik' => '8080'] as $service => $port) {
                foreach ($services[$service]['ports'] ?? [] as $mapping) {
                    if (str_ends_with((string) $mapping, ":{$port}") || str_contains((string) $mapping, ":{$port}:")) {
                        $this->assertStringStartsWith('127.0.0.1:', (string) $mapping, "{$file}: {$service} ({$mapping}) debe publicarse solo en localhost (Redis sin contraseña, bases con credenciales de desarrollo).");
                    }
                }
            }
        }

        // artisan serve con varios workers exige --no-reload (si no, Laravel ignora PHP_CLI_SERVER_WORKERS).
        $hybrid = Yaml::parse($this->read('docker-compose.hybrid.yml'))['services']['php'];
        $this->assertSame('4', (string) $hybrid['environment']['PHP_CLI_SERVER_WORKERS']);
        $this->assertStringContainsString('--no-reload', $hybrid['command']);
    }

    #[Test]
    public function nginx_compresses_and_caches_the_hashed_assets() : void
    {
        $conf = $this->read('docker/nginx/app.conf');

        $this->assertMatchesRegularExpression('/^\s*gzip on;/m', $conf);
        $this->assertMatchesRegularExpression('/location \^~ \/build\/ \{[^}]*expires 1y;[^}]*immutable/s', $conf);
        // El bloque de /build/ no puede caer a index.php: un asset inexistente debe ser 404, no una página de Laravel.
        $this->assertMatchesRegularExpression('/location \^~ \/build\/ \{[^}]*try_files \$uri =404;/s', $conf);
    }

    #[Test]
    public function php_limits_are_real_and_cover_the_largest_upload_the_app_validates() : void
    {
        // Las imágenes oficiales de PHP no traen php.ini y los Dockerfiles solo declaraban ENV que nadie leía:
        // en la práctica regía upload_max_filesize=2M / post_max_size=8M, y KYC valida 3 archivos de hasta 10 MB.
        $ini = $this->read('docker/php/app.ini');

        $upload = $this->megabytes($ini, 'upload_max_filesize', 'PHP_UPLOAD_MAX_FILESIZE');
        $post = $this->megabytes($ini, 'post_max_size', 'PHP_POST_MAX_SIZE');

        $this->assertGreaterThanOrEqual(10, $upload, 'upload_max_filesize debe admitir los 10 MB que valida KYC.');
        $this->assertGreaterThanOrEqual(30, $post, 'post_max_size debe admitir los 3 archivos de 10 MB de KYC.');

        preg_match('/client_max_body_size\s+(\d+)M;/', $this->read('docker/nginx/app.conf'), $nginx);
        $this->assertGreaterThanOrEqual($post, (int) ($nginx[1] ?? 0), 'nginx debe aceptar al menos lo que acepta PHP.');

        foreach (['Dockerfile.dev', 'Dockerfile.prod'] as $dockerfile) {
            $this->assertStringContainsString('docker/php/app.ini', $this->read($dockerfile), "{$dockerfile} no instala docker/php/app.ini.");
        }
    }

    #[Test]
    public function the_production_image_is_hardened_and_does_not_ship_node() : void
    {
        $prod = $this->read('docker/php/prod.ini');
        $this->assertMatchesRegularExpression('/^display_errors\s*=\s*Off/mi', $prod);
        $this->assertMatchesRegularExpression('/^expose_php\s*=\s*Off/mi', $prod);
        $this->assertStringContainsString('docker/php/prod.ini', $this->read('Dockerfile.prod'));

        $dockerfile = $this->read('Dockerfile.prod');

        // El frontend se compila en su propia etapa: la imagen final no instala ni borra nodejs/npm.
        $this->assertStringContainsString('AS assets', $dockerfile);
        $production = substr($dockerfile, (int) strpos($dockerfile, 'AS production'), (int) strpos($dockerfile, 'AS web') - (int) strpos($dockerfile, 'AS production'));
        $this->assertStringNotContainsString('nodejs', $production);
        $this->assertStringNotContainsString('pnpm', $production);

        // Sin VITE_API_URL el build antes se saltaba el frontend en silencio.
        $this->assertStringContainsString('VITE_API_URL es obligatorio', $dockerfile);

        // Comprobación de extensiones al construir y composer sin ':latest' (builds reproducibles).
        $this->assertStringContainsString('extension_loaded', $dockerfile);
        $this->assertStringContainsString('extension_loaded', $this->read('Dockerfile.dev'));
        foreach (['Dockerfile.dev', 'Dockerfile.prod'] as $file) {
            $this->assertStringNotContainsString('composer:latest', $this->read($file), "{$file}: fija composer (composer:2).");
        }
    }

    /** Valor por defecto, en MB, de una directiva del tipo `clave = ${VAR:-100M}`. */
    private function megabytes(string $ini, string $key, string $variable) : int
    {
        $this->assertSame(1, preg_match('/^' . $key . '\s*=\s*\$\{' . $variable . ':-(\d+)M\}/m', $ini, $m), "{$key} debe leer {$variable} con un valor por defecto en M.");

        return (int) $m[1];
    }

    private function read(string $path) : string
    {
        $full = base_path($path);
        $this->assertFileExists($full);

        return (string) file_get_contents($full);
    }
}
