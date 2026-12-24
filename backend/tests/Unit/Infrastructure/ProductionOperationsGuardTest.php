<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure;

use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Guarda de operación: si alguien añade un comando programado, un worker o un servicio sin las protecciones que
 * evitan que un hueco operativo tire Bingo o Trivia, esta prueba falla en CI.
 */
class ProductionOperationsGuardTest extends TestCase
{
    #[Test]
    public function every_scheduled_command_runs_in_background_with_a_short_overlap_lock() : void
    {
        $events = app(Schedule::class)->events();
        $this->assertNotEmpty($events);

        foreach ($events as $event) {
            $name = $event->command ?? $event->description ?? '(sin nombre)';

            $this->assertTrue($event->runInBackground, "{$name}: debe correr en segundo plano (si no, uno colgado atrasa a los demás).");

            if ($event->withoutOverlapping) {
                $this->assertLessThanOrEqual(60, $event->expiresAt, "{$name}: el candado de solapamiento no debe durar más de 60 min (por defecto son 1440).");
            }
        }
    }

    #[Test]
    public function the_production_stack_caps_redis_memory_and_rotates_container_logs() : void
    {
        $services = $this->services();

        $redis = implode(' ', (array) $services['redis']['command']);
        $this->assertStringContainsString('--maxmemory ', $redis);
        $this->assertStringContainsString('noeviction', $redis);

        foreach ($services as $name => $service) {
            $this->assertSame('10m', $service['logging']['options']['max-size'] ?? null, "{$name}: sin rotación de logs el disco se llena.");
        }

        $this->assertSame(['php', 'artisan', 'schedule:work'], $services['scheduler']['command']);
    }

    #[Test]
    public function the_queue_redelivery_window_is_longer_than_every_worker_timeout() : void
    {
        $retryAfter = (int) config('queue.connections.redis.retry_after');

        foreach ($this->services() as $name => $service) {
            $command = $service['command'] ?? [];
            if (! is_array($command) || ! in_array('queue:work', $command, true)) {
                continue;
            }

            // El worker del sorteo usa su propia conexión (retry_after propio); el resto, la de Redis.
            $isDedicated = in_array('bingo-draw', $command, true);
            $timeout = $this->optionValue($command, '--timeout');
            $limit = $isDedicated ? (int) config('queue.connections.bingo-draw.retry_after') : $retryAfter;

            if ($timeout === null || $timeout === 0) {
                $this->assertTrue($isDedicated, "{$name}: sin --timeout solo se admite en el worker del sorteo.");

                continue;
            }

            $this->assertGreaterThan($timeout, $limit, "{$name}: retry_after ({$limit} s) debe ser mayor que --timeout ({$timeout} s) o el trabajo se duplica.");
        }
    }

    #[Test]
    public function the_traefik_labels_of_reverb_survive_the_autoheal_label() : void
    {
        $labels = $this->services()['reverb']['labels'];

        $this->assertContains('traefik.enable=true', $labels);
        $this->assertContains('autoheal=true', $labels);
    }

    #[Test]
    public function workers_scheduler_and_reverb_have_liveness_healthchecks() : void
    {
        $services = $this->services();

        foreach (['queue', 'queue-bingo-draw', 'bingo-refunds'] as $name) {
            $test = implode(' ', $services[$name]['healthcheck']['test'] ?? []);
            $this->assertStringContainsString('ops:health worker', $test, "{$name}: sin healthcheck de latido.");
            $this->assertSame('true', $services[$name]['environment']['WORKER_HEALTH_ENABLED'] ?? null, "{$name}: no escribe latido.");
        }

        $this->assertStringContainsString('ops:health scheduler', implode(' ', $services['scheduler']['healthcheck']['test'] ?? []));
        $this->assertStringContainsString('8080', implode(' ', $services['reverb']['healthcheck']['test'] ?? []));

        // El reinicio automático es opcional (monta el socket de Docker): desactivado por defecto con un perfil.
        $this->assertSame(['autoheal'], $services['autoheal']['profiles']);
    }

    /** @param array<int, string> $command */
    private function optionValue(array $command, string $option) : ?int
    {
        foreach ($command as $part) {
            if (str_starts_with($part, $option . '=')) {
                return (int) substr($part, strlen($option) + 1);
            }
        }

        return null;
    }

    /** @return array<string, array<string, mixed>> */
    private function services() : array
    {
        return Yaml::parseFile(base_path('docker-compose.prod.yml'))['services'];
    }
}
