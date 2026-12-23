<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up() : void
    {
        if (! Schema::hasColumn('wallet_movements', 'rejection_code')) {
            Schema::table('wallet_movements', function(Blueprint $table) {
                $table->string('rejection_code', 30)->nullable()->after('player_message')
                    ->comment('Motivo clasificado del rechazo (ver WalletMovement::REJECTION_CODES)');
                $table->index(['status', 'rejection_code'], 'idx_wallet_movements_status_rejection_code');
            });
        }
    }

    public function down() : void
    {
        if (Schema::hasColumn('wallet_movements', 'rejection_code')) {
            Schema::table('wallet_movements', function(Blueprint $table) {
                $table->dropIndex('idx_wallet_movements_status_rejection_code');
                $table->dropColumn('rejection_code');
            });
        }
    }
};
