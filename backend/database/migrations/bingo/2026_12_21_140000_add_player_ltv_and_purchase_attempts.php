<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * 1) Valor del jugador (LTV): gasto y premios acumulados por sala y primera
 *    compra del usuario. Backfill del gasto desde los lotes de compra directa
 *    (seller_type USER) ACTIVOS; los lotes previos al #156 no incluyen recargos.
 * 2) bingo_purchase_attempts: compras rechazadas (saldo, precio cambiado,
 *    duplicada, sala llena/cerrada…) para medir la venta perdida y por qué.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::dropIfExists('bingo_purchase_attempts');

        if (Schema::hasColumn('users', 'first_purchase_at')) {
            Schema::table('users', fn (Blueprint $t) => $t->dropColumn('first_purchase_at'));
        }

        Schema::table('bingo_room_users', function(Blueprint $table) {
            foreach (['amount_spent_usd', 'prize_won_usd', 'first_purchase_at', 'last_purchase_at'] as $col) {
                if (Schema::hasColumn('bingo_room_users', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }

    public function up() : void
    {
        if (! Schema::hasColumn('bingo_room_users', 'amount_spent_usd')) {
            Schema::table('bingo_room_users', function(Blueprint $table) {
                $table->decimal('amount_spent_usd', 14, 3)->default(0)
                    ->comment('Gastado por el jugador en esta sala con su billetera (USD, neto de reembolsos)');
                $table->decimal('prize_won_usd', 14, 3)->default(0)
                    ->comment('Premios generados a sus cartones en esta sala (USD)');
                $table->timestamp('first_purchase_at')->nullable();
                $table->timestamp('last_purchase_at')->nullable();
            });

            DB::statement("UPDATE bingo_room_users SET amount_spent_usd = COALESCE((SELECT SUM(l.sale_amount / l.exchange_rate) FROM bingo_card_lots l WHERE l.room_user_id = bingo_room_users.id AND l.seller_type = 'USER' AND l.status = 'ACTIVE' AND l.exchange_rate > 0), 0)");
            DB::statement("UPDATE bingo_room_users SET first_purchase_at = (SELECT MIN(l.created_at) FROM bingo_card_lots l WHERE l.room_user_id = bingo_room_users.id AND l.seller_type = 'USER'), last_purchase_at = (SELECT MAX(l.created_at) FROM bingo_card_lots l WHERE l.room_user_id = bingo_room_users.id AND l.seller_type = 'USER')");
            DB::statement('UPDATE bingo_room_users SET prize_won_usd = COALESCE((SELECT SUM(p.usd_amount) FROM bingo_card_prizes p WHERE p.room_user_id = bingo_room_users.id AND p.prize_status <> \'cancelled\'), 0)');
        }

        if (! Schema::hasColumn('users', 'first_purchase_at')) {
            Schema::table('users', function(Blueprint $table) {
                $table->timestamp('first_purchase_at')->nullable();
            });

            DB::statement('UPDATE users SET first_purchase_at = (SELECT MIN(r.first_purchase_at) FROM bingo_room_users r WHERE r.user_id = users.id AND r.first_purchase_at IS NOT NULL)');
        }

        if (! Schema::hasTable('bingo_purchase_attempts')) {
            Schema::create('bingo_purchase_attempts', function(Blueprint $table) {
                $table->snowflake('id')->primary();
                $table->foreignSnowflake('user_id')->nullable();
                $table->foreignSnowflake('room_id')->nullable();
                $table->string('error_code', 60);
                $table->unsignedSmallInteger('card_count')->default(0);
                $table->unsignedSmallInteger('custom_count')->default(0);
                $table->unsignedSmallInteger('special_count')->default(0);
                $table->decimal('required_amount', 14, 4)->nullable()->comment('Importe que se intentó cobrar, si se conoce');
                $table->decimal('wallet_balance', 14, 4)->nullable()->comment('Saldo jugable al fallar, si se conoce');
                $table->timestamps();

                $table->index(['room_id', 'error_code'], 'idx_purchase_attempts_room_code');
                $table->index(['user_id', 'created_at'], 'idx_purchase_attempts_user');
                $table->index('created_at', 'idx_purchase_attempts_created');
            });
        }
    }
};
