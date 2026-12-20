<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Usuario al que el admin autorizó acreditar el premio de un comprador externo
 * ya convertido a cuenta. Sin este valor, el premio externo nunca se acredita
 * a ninguna billetera (ver BingoPrizeReviewService::creditToConvertedAccount).
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::table('bingo_card_prizes', function(Blueprint $table) {
            $table->dropForeign(['beneficiary_user_id']);
            $table->dropColumn('beneficiary_user_id');
        });
    }

    public function up() : void
    {
        Schema::table('bingo_card_prizes', function(Blueprint $table) {
            $table->foreignSnowflake('beneficiary_user_id')->nullable()->after('external_player_id')
                ->constrained('users')->nullOnDelete();
        });
    }
};
