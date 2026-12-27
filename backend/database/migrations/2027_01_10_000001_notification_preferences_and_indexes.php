<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * - notification_muted_types: tipos que el jugador silenció (solo los de config('notifications.mutable_types')).
 * - Índices compuestos de la lista y de las no leídas por jugador, y (is_read, created_at) para la purga de antiguas.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::dropIfExists('notification_muted_types');

        Schema::table('notifications', function(Blueprint $table) {
            foreach (['idx_notif_user_created', 'idx_notif_user_read_created', 'idx_notif_read_created'] as $index) {
                if (Schema::hasIndex('notifications', $index)) {
                    $table->dropIndex($index);
                }
            }
        });
    }

    public function up() : void
    {
        Schema::create('notification_muted_types', function(Blueprint $table) {
            $table->foreignSnowflake('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 50);
            $table->timestamp('created_at')->useCurrent();

            $table->primary(['user_id', 'type']);
            $table->index('type', 'idx_notif_muted_type');
        });

        Schema::table('notifications', function(Blueprint $table) {
            $table->index(['user_id', 'created_at'], 'idx_notif_user_created');
            $table->index(['user_id', 'is_read', 'created_at'], 'idx_notif_user_read_created');
            $table->index(['is_read', 'created_at'], 'idx_notif_read_created');
        });
    }
};
