<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de entregas (correo y push: tipo, estado, dominio del destinatario; sin direcciones ni contenido) y
 * suscripciones Web Push de los navegadores de cada usuario.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::dropIfExists('push_subscriptions');
        Schema::dropIfExists('delivery_logs');

        if (Schema::hasColumn('notifications', 'push_status')) {
            Schema::table('notifications', function(Blueprint $table) {
                $table->dropColumn(['push_status', 'push_sent_at']);
            });
        }
    }

    public function up() : void
    {
        Schema::create('delivery_logs', function(Blueprint $table) {
            $table->id();
            $table->string('channel', 10)->comment('mail | push');
            $table->string('type', 60);
            $table->string('status', 10)->comment('sent | failed | expired');
            $table->string('recipient_domain', 100)->nullable()->comment('Solo el dominio del correo (gmail.com…), nunca la dirección');
            $table->string('error', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('created_at', 'idx_delivery_logs_created');
            $table->index(['channel', 'type', 'status', 'created_at'], 'idx_delivery_logs_lookup');
        });

        Schema::create('push_subscriptions', function(Blueprint $table) {
            $table->id();
            $table->foreignSnowflake('user_id')->constrained('users')->cascadeOnDelete();
            $table->char('endpoint_hash', 64)->unique();
            $table->text('endpoint');
            $table->text('p256dh')->comment('Cifrado con APP_KEY');
            $table->text('auth')->comment('Cifrado con APP_KEY');
            $table->string('user_agent', 255)->nullable();
            $table->unsignedTinyInteger('failures')->default(0);
            $table->timestamp('last_success_at')->nullable();
            $table->timestamps();

            $table->index('user_id', 'idx_push_subscriptions_user');
        });

        if (! Schema::hasColumn('notifications', 'push_status')) {
            Schema::table('notifications', function(Blueprint $table) {
                $table->string('push_status', 20)->nullable();
                $table->timestamp('push_sent_at')->nullable();
            });
        }
    }
};
