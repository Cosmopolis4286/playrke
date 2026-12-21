<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Snapshot final de la sala (bingo_room_stats): ocupación, compradores, ticket,
 * bono usado, reembolsos y recargos, y las métricas del sorteo En Vivo (bolas
 * dadas a mano, pausas y avisos del presentador). Las salas ya cerradas quedan
 * en NULL hasta que se recalculen (el snapshot se calcula al cerrar la sala).
 */
return new class extends Migration
{
    private const COLUMNS = [
        'capacity_cards', 'occupancy_pct', 'buyers', 'new_players', 'returning_players',
        'avg_ticket_usd', 'bonus_used_usd', 'refunded_usd', 'surcharge_usd',
        'host_balls', 'pauses_count', 'paused_seconds', 'announcements_count',
    ];

    public function down() : void
    {
        Schema::table('bingo_room_stats', function(Blueprint $table) {
            foreach (self::COLUMNS as $col) {
                if (Schema::hasColumn('bingo_room_stats', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }

    public function up() : void
    {
        if (Schema::hasColumn('bingo_room_stats', 'occupancy_pct')) {
            return;
        }

        Schema::table('bingo_room_stats', function(Blueprint $table) {
            $table->unsignedInteger('capacity_cards')->nullable()->comment('Tope de cartones de la sala (max_cards_to_start)');
            $table->decimal('occupancy_pct', 6, 2)->nullable()->comment('Cartones vendidos / tope');
            $table->unsignedInteger('buyers')->nullable()->comment('Jugadores que compraron');
            $table->unsignedInteger('new_players')->nullable()->comment('Su primera compra en la plataforma fue en esta sala');
            $table->unsignedInteger('returning_players')->nullable();
            $table->decimal('avg_ticket_usd', 14, 3)->nullable()->comment('Ingreso por compra (lote), USD');
            $table->decimal('bonus_used_usd', 14, 3)->nullable()->comment('Pagado con bono, USD');
            $table->decimal('refunded_usd', 14, 3)->nullable()->comment('Lotes reembolsados, USD');
            $table->decimal('surcharge_usd', 14, 3)->nullable()->comment('Recargos de personalizar/dorados vigentes, USD');
            $table->unsignedInteger('host_balls')->nullable()->comment('Bolas dadas a mano por el presentador');
            $table->unsignedInteger('pauses_count')->nullable();
            $table->unsignedInteger('paused_seconds')->nullable();
            $table->unsignedInteger('announcements_count')->nullable();
        });
    }
};
