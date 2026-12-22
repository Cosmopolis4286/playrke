<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 1) user_security_events: historial de acceso y de cambios de credenciales
 *    (login ok/fallido, cierre de sesión, contraseña, PIN de retiro, suplantación).
 *    Nunca guarda contraseñas, PIN ni tokens. En un login fallido de un usuario
 *    desconocido solo queda el identificador tecleado (truncado) para detectar
 *    ataques de fuerza bruta.
 * 2) user_consent_events: historial de aceptaciones (términos de uso, etc.) con
 *    versión, IP y navegador. users.tos_accepted_* solo guarda la última; esta
 *    tabla conserva la prueba de cada versión aceptada. Se rellena con lo ya
 *    aceptado (source = backfill).
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::dropIfExists('user_consent_events');
        Schema::dropIfExists('user_security_events');
    }

    public function up() : void
    {
        if (! Schema::hasTable('user_security_events')) {
            Schema::create('user_security_events', function(Blueprint $table) {
                $table->snowflake('id')->primary();
                $table->foreignSnowflake('user_id')->nullable();
                $table->string('event', 40);
                $table->string('identifier', 120)->nullable()->comment('Solo en login fallido sin usuario');
                $table->string('ip_address', 45)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->string('device', 10)->nullable()->comment('web | mobile | other');
                $table->boolean('is_new_ip')->default(false)->comment('Primer acceso desde esta IP para el usuario');
                $table->json('metadata')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['user_id', 'created_at'], 'idx_user_security_events_user_created');
                $table->index(['event', 'created_at'], 'idx_user_security_events_event_created');
                $table->index(['ip_address', 'created_at'], 'idx_user_security_events_ip_created');
            });
        }

        if (! Schema::hasTable('user_consent_events')) {
            Schema::create('user_consent_events', function(Blueprint $table) {
                $table->snowflake('id')->primary();
                $table->foreignSnowflake('user_id');
                $table->string('type', 30)->comment('tos');
                $table->string('action', 12)->default('accepted')->comment('accepted | revoked');
                $table->string('document_version', 30)->nullable();
                $table->string('source', 20)->nullable()->comment('register | banner | profile | backfill');
                $table->string('ip_address', 45)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['user_id', 'type', 'created_at'], 'idx_user_consent_events_user_type');
                $table->index(['type', 'document_version'], 'idx_user_consent_events_type_version');
            });

            // Lo ya aceptado hasta hoy (solo la última versión de cada usuario).
            \Illuminate\Support\Facades\DB::table('users')
                ->whereNotNull('tos_accepted_version')
                ->whereNotNull('tos_accepted_at')
                ->orderBy('id')
                ->chunk(500, function($users) {
                    $rows = [];
                    foreach ($users as $u) {
                        $rows[] = [
                            'id' => \App\Models\UserConsentEvent::generateSnowflakeId(),
                            'user_id' => $u->id,
                            'type' => 'tos',
                            'action' => 'accepted',
                            'document_version' => $u->tos_accepted_version,
                            'source' => 'backfill',
                            'ip_address' => $u->tos_accepted_ip,
                            'user_agent' => null,
                            'created_at' => $u->tos_accepted_at,
                        ];
                    }
                    \Illuminate\Support\Facades\DB::table('user_consent_events')->insert($rows);
                });
        }
    }
};
