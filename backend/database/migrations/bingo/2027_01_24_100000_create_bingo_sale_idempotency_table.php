<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Idempotencia de la venta de cartones del punto de venta: una clave por intento de venta (la genera el cliente y la
 * reutiliza al reintentar). La fila nace PROCESSING antes de vender y pasa a DONE (con la respuesta) dentro de la misma
 * transacción de la venta, así que "vendida" y "marcada" son atómicas. Se limpia con bingo:prune-sale-idempotency.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::dropIfExists('bingo_sale_idempotency');
    }

    public function up() : void
    {
        if (Schema::hasTable('bingo_sale_idempotency')) {
            return;
        }

        Schema::create('bingo_sale_idempotency', function(Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_user_id');
            $table->char('key_hash', 64)->comment('sha256 de la clave que envía el cliente');
            $table->char('request_hash', 64)->comment('Huella de la venta: la misma clave con otra venta se rechaza');
            $table->enum('status', ['PROCESSING', 'DONE'])->default('PROCESSING');
            $table->json('response')->nullable();
            $table->timestamps();

            $table->unique(['seller_user_id', 'key_hash'], 'uniq_bingo_sale_idem_seller_key');
            $table->index('created_at', 'idx_bingo_sale_idem_created');
        });
    }
};
