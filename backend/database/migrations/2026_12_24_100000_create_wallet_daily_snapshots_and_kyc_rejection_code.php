<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up() : void
    {
        if (! Schema::hasTable('wallet_daily_snapshots')) {
            Schema::create('wallet_daily_snapshots', function(Blueprint $table) {
                $table->snowflake('id')->primary();
                $table->date('snapshot_date');
                $table->foreignSnowflake('currency_id');
                $table->unsignedInteger('wallets_count')->default(0);
                $table->unsignedInteger('wallets_with_balance')->default(0);
                $table->decimal('total_balance', 18, 2)->default(0)->comment('Pasivo: saldo real de jugadores');
                $table->decimal('total_bonus', 18, 2)->default(0);
                $table->decimal('total_pending_debt', 18, 2)->default(0);
                $table->decimal('total_held', 18, 2)->default(0)->comment('Retenido en holds activos');
                $table->timestamps();

                $table->unique(['snapshot_date', 'currency_id'], 'uniq_wallet_snapshot_day_currency');
            });
        }

        if (! Schema::hasColumn('kyc_documents', 'rejection_code')) {
            Schema::table('kyc_documents', function(Blueprint $table) {
                $table->string('rejection_code', 30)->nullable()->after('rejection_reason')
                    ->comment('blurry | expired | mismatch | incomplete | suspected_fraud | other');
                $table->index('rejection_code');
            });
        }
    }

    public function down() : void
    {
        Schema::dropIfExists('wallet_daily_snapshots');
        if (Schema::hasColumn('kyc_documents', 'rejection_code')) {
            Schema::table('kyc_documents', function(Blueprint $table) {
                $table->dropIndex(['rejection_code']);
                $table->dropColumn('rejection_code');
            });
        }
    }
};
