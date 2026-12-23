<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * Dominio Stop (Basta / Tutti Frutti). Sus migraciones viven en
 * database/migrations/stop/, que artisan migrate no escanea por sí solo
 * (mismo motivo que BingoServiceProvider/TriviaServiceProvider).
 */
class StopServiceProvider extends ServiceProvider
{
    public function boot() : void
    {
        $this->loadMigrationsFrom(database_path('migrations/stop'));
        $this->mergeConfigFrom(config_path('stop.php'), 'stop');
    }
}
