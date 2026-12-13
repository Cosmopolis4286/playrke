<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Cierre de caja diario por vendedor y moneda.
 *
 * El revisor (agencia/comercializadora/admin) cuenta el efectivo que el vendedor
 * entrega por sus ventas aprobadas del día y registra lo contado frente a lo
 * esperado. La diferencia queda auditada. Un día/vendedor/moneda se cierra una
 * sola vez (índice único).
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::dropIfExists('bingo_cash_closings');
    }

    public function up() : void
    {
        if (Schema::hasTable('bingo_cash_closings')) {
            return;
        }

        Schema::create('bingo_cash_closings', function(Blueprint $table) {
            $table->snowflake('id');
            $table->unsignedBigInteger('seller_user_id');
            $table->unsignedBigInteger('currency_id');
            $table->date('closing_date');
            $table->unsignedInteger('payments_count')->default(0);
            $table->decimal('expected_amount', 12, 2);
            $table->decimal('counted_amount', 12, 2);
            $table->decimal('difference', 12, 2)->comment('contado - esperado (negativo = faltante)');
            $table->string('notes', 500)->nullable();
            $table->unsignedBigInteger('closed_by_user_id');
            $table->string('closed_by_role', 20);
            $table->timestamps();

            $table->unique(['seller_user_id', 'currency_id', 'closing_date'], 'bingo_cash_closing_unique');
            $table->index(['closing_date', 'closed_by_user_id']);
        });
    }
};
