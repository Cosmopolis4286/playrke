<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up() : void
    {
        if (! Schema::hasTable('notification_daily_stats')) {
            Schema::create('notification_daily_stats', function(Blueprint $table) {
                $table->date('stat_date');
                $table->string('type', 50);
                $table->unsignedInteger('sent')->default(0);
                $table->unsignedInteger('read_count')->default(0);
                $table->unsignedBigInteger('read_minutes_sum')->default(0)->comment('Suma de minutos entre envío y lectura (solo leídas)');
                $table->timestamps();

                $table->primary(['stat_date', 'type']);
            });

            // Lo que todavía no se ha purgado (notifications:prune conserva ~30 días).
            DB::statement("
                INSERT IGNORE INTO notification_daily_stats (stat_date, type, sent, read_count, read_minutes_sum, created_at, updated_at)
                SELECT DATE(created_at), type, COUNT(*), COALESCE(SUM(is_read = 1), 0),
                    COALESCE(SUM(CASE WHEN is_read = 1 AND read_at IS NOT NULL THEN GREATEST(TIMESTAMPDIFF(MINUTE, created_at, read_at), 0) END), 0), NOW(), NOW()
                FROM notifications GROUP BY DATE(created_at), type
            ");
        }

        if (! Schema::hasColumn('user_suspensions', 'outcome')) {
            Schema::table('user_suspensions', function(Blueprint $table) {
                $table->string('outcome', 20)->nullable()->after('resolution_notes')
                    ->comment('confirmed | false_positive | other (al resolver)');
                $table->index('outcome');
            });
        }
    }

    public function down() : void
    {
        Schema::dropIfExists('notification_daily_stats');
        if (Schema::hasColumn('user_suspensions', 'outcome')) {
            Schema::table('user_suspensions', function(Blueprint $table) {
                $table->dropIndex(['outcome']);
                $table->dropColumn('outcome');
            });
        }
    }
};
