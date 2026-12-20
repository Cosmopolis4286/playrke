<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Remesas de la agencia a la comercializadora.
 *
 * Cuando la agencia valida un pago (jugador externo), el dinero queda en la red
 * de la agencia: lo que no es comisión del vendedor ni de la agencia lo debe
 * remitir a la cuenta de su comercializadora. Este libro registra esas remesas
 * y la comercializadora las confirma o disputa.
 *
 *  - commerce_receiving_accounts: cuentas donde la comercializadora recibe.
 *  - bingo_agency_remittances: remesa declarada por la agencia (PENDING) →
 *    CONFIRMED / DISPUTED por la comercializadora.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::dropIfExists('bingo_agency_remittances');
        Schema::dropIfExists('commerce_receiving_accounts');
    }

    public function up() : void
    {
        if (! Schema::hasTable('commerce_receiving_accounts')) {
            Schema::create('commerce_receiving_accounts', function(Blueprint $table) {
                $table->snowflake('id')->primary();
                $table->foreignSnowflake('commerce_id')->constrained('commerces')->cascadeOnDelete()->cascadeOnUpdate();
                $table->foreignSnowflake('currency_id')->constrained('currencies')->restrictOnDelete()->cascadeOnUpdate();
                $table->string('method', 30)->comment('pago_movil, transferencia, zelle, binance, efectivo, otro');
                $table->string('label', 80);
                $table->string('bank_name', 80)->nullable();
                $table->string('holder_name', 120);
                $table->string('holder_document', 40)->nullable();
                $table->string('account_identifier', 120)->comment('Número de cuenta, teléfono, correo o ID de pago');
                $table->enum('status', ['ACTIVE', 'INACTIVE'])->default('ACTIVE');
                $table->timestamps();

                $table->index(['commerce_id', 'currency_id', 'status'], 'idx_commerce_accounts_lookup');
            });
        }

        if (! Schema::hasTable('bingo_agency_remittances')) {
            Schema::create('bingo_agency_remittances', function(Blueprint $table) {
                $table->snowflake('id')->primary();
                $table->foreignSnowflake('subsidiary_id')->constrained('subsidiaries')->restrictOnDelete()->cascadeOnUpdate();
                $table->foreignSnowflake('commerce_id')->constrained('commerces')->restrictOnDelete()->cascadeOnUpdate();
                $table->foreignSnowflake('currency_id')->constrained('currencies')->restrictOnDelete()->cascadeOnUpdate();
                $table->unsignedBigInteger('receiving_account_id')->nullable()->comment('Cuenta de la comercializadora a la que se envió');
                $table->decimal('amount', 12, 2);
                $table->string('reference', 100)->comment('Referencia de la transferencia');
                $table->string('proof_path', 500)->nullable()->comment('Comprobante en disco privado');
                $table->string('notes', 500)->nullable();
                $table->enum('status', ['PENDING', 'CONFIRMED', 'DISPUTED'])->default('PENDING');
                $table->unsignedBigInteger('created_by_user_id');
                $table->unsignedBigInteger('resolved_by_user_id')->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->string('resolution_notes', 500)->nullable();
                $table->timestamps();

                $table->index(['subsidiary_id', 'currency_id', 'status'], 'idx_remittances_agency');
                $table->index(['commerce_id', 'status'], 'idx_remittances_commerce');
            });
        }
    }
};
