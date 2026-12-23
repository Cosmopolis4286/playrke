<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function down() : void
    {
        Schema::dropIfExists('telegram_links');

        if (Schema::hasColumn('notifications', 'telegram_status')) {
            Schema::table('notifications', function(Blueprint $table) {
                $table->dropColumn(['telegram_status', 'telegram_sent_at']);
            });
        }

        if (Schema::hasColumn('notification_daily_stats', 'telegram_sent')) {
            Schema::table('notification_daily_stats', function(Blueprint $table) {
                $table->dropColumn(['telegram_sent', 'telegram_failed', 'telegram_blocked']);
            });
        }
    }

    public function up() : void
    {
        if (! Schema::hasTable('telegram_links')) {
            Schema::create('telegram_links', function(Blueprint $table) {
                $table->snowflake('id')->primary();
                $table->foreignSnowflake('user_id')->constrained('users')->cascadeOnUpdate()->cascadeOnDelete()->unique();
                $table->string('chat_id', 32)->unique()->comment('Chat privado de Telegram del usuario');
                $table->string('telegram_username', 64)->nullable();
                $table->boolean('enabled')->default(true)->comment('El usuario quiere recibir avisos por Telegram');
                $table->timestamp('blocked_at')->nullable()->comment('Telegram rechazó el envío (el usuario bloqueó o borró el bot)');
                $table->timestamp('linked_at')->useCurrent();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('notifications', 'telegram_status')) {
            Schema::table('notifications', function(Blueprint $table) {
                $table->string('telegram_status', 10)->nullable()->comment('sent | failed | blocked (null = no se intentó por Telegram)');
                $table->timestamp('telegram_sent_at')->nullable();
            });
        }

        if (! Schema::hasColumn('notification_daily_stats', 'telegram_sent')) {
            Schema::table('notification_daily_stats', function(Blueprint $table) {
                $table->unsignedInteger('telegram_sent')->default(0);
                $table->unsignedInteger('telegram_failed')->default(0);
                $table->unsignedInteger('telegram_blocked')->default(0);
            });
        }
    }
};
