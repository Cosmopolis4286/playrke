<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up() : void
    {
        if (! Schema::hasColumn('users', 'first_deposit_at')) {
            Schema::table('users', function(Blueprint $table) {
                $table->string('signup_source', 60)->nullable()->comment('utm_source, o direct / referral');
                $table->string('signup_medium', 60)->nullable();
                $table->string('signup_campaign', 100)->nullable();
                $table->string('signup_referrer', 120)->nullable()->comment('Dominio desde el que llegó (sin ruta)');
                $table->string('signup_device', 10)->nullable()->comment('web | mobile | other');
                $table->timestamp('first_deposit_at')->nullable()->comment('Primer depósito acreditado');

                $table->index('signup_source');
                $table->index('first_deposit_at');
            });

            // Primer depósito ya acreditado hasta hoy (USDT a billetera + compras de productos).
            DB::statement("
                UPDATE users u
                JOIN (
                    SELECT user_id, MIN(at) AS first_at FROM (
                        SELECT user_id, credited_at AS at FROM usdt_deposit_orders WHERE status = 'CREDITED' AND credited_at IS NOT NULL
                        UNION ALL
                        SELECT user_id, COALESCE(confirmed_at, updated_at) AS at FROM payment_orders WHERE status = 'CREDITED'
                    ) d GROUP BY user_id
                ) f ON f.user_id = u.id
                SET u.first_deposit_at = f.first_at
            ");
        }

        if (! Schema::hasTable('acquisition_costs')) {
            Schema::create('acquisition_costs', function(Blueprint $table) {
                $table->snowflake('id')->primary();
                $table->string('source', 60)->comment('Mismo valor que users.signup_source');
                $table->string('campaign', 100)->nullable();
                $table->date('spent_on');
                $table->decimal('amount_usd', 12, 2);
                $table->string('note', 200)->nullable();
                $table->foreignSnowflake('created_by')->nullable();
                $table->timestamps();

                $table->index(['spent_on', 'source']);
            });
        }
    }

    public function down() : void
    {
        Schema::dropIfExists('acquisition_costs');
        if (Schema::hasColumn('users', 'first_deposit_at')) {
            Schema::table('users', function(Blueprint $table) {
                $table->dropIndex(['signup_source']);
                $table->dropIndex(['first_deposit_at']);
                $table->dropColumn(['signup_source', 'signup_medium', 'signup_campaign', 'signup_referrer', 'signup_device', 'first_deposit_at']);
            });
        }
    }
};
