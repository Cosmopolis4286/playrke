<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/*
 * Premios de referido:
 *  - review_status (granted | pending_review | rejected): los de la misma IP que el referente no dan XP hasta que un admin decida.
 *  - Un solo premio por referido (índice único). Duplicados históricos: se conserva el más antiguo.
 *  - La auditoría sobrevive al borrado físico de usuarios (FK en SET NULL en vez de CASCADE).
 *  - Índices para la cola de revisión y el tope diario.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::table('referral_xp_awards', function(Blueprint $table) {
            $table->dropUnique('uniq_referral_award_referred');
            $table->dropIndex('idx_referral_review_created');
            $table->dropColumn(['review_status', 'reviewed_by', 'reviewed_at']);
        });
    }

    public function up() : void
    {
        // Duplicados previos al índice único.
        $dups = DB::table('referral_xp_awards')->select('referred_user_id')->whereNotNull('referred_user_id')->groupBy('referred_user_id')->havingRaw('COUNT(*) > 1')->pluck('referred_user_id');
        foreach ($dups as $referred) {
            $keep = DB::table('referral_xp_awards')->where('referred_user_id', $referred)->orderBy('created_at')->orderBy('id')->value('id');
            $removed = DB::table('referral_xp_awards')->where('referred_user_id', $referred)->where('id', '!=', $keep)->delete();
            Log::warning('[Referidos] Premios duplicados eliminados antes del índice único', ['referred_user_id' => $referred, 'removed' => $removed]);
        }

        Schema::table('referral_xp_awards', function(Blueprint $table) {
            $table->dropForeign(['referrer_id']);
            $table->dropForeign(['referred_user_id']);
        });

        Schema::table('referral_xp_awards', function(Blueprint $table) {
            $table->string('review_status', 20)->default('granted')->after('xp_amount');
            $table->foreignSnowflake('reviewed_by')->nullable()->after('revoked_reason')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');

            $table->unsignedBigInteger('referrer_id')->nullable()->change();
            $table->unsignedBigInteger('referred_user_id')->nullable()->change();
        });

        Schema::table('referral_xp_awards', function(Blueprint $table) {
            $table->foreign('referrer_id')->references('id')->on('users')->onUpdate('cascade')->nullOnDelete();
            $table->foreign('referred_user_id')->references('id')->on('users')->onUpdate('cascade')->nullOnDelete();
            $table->unique('referred_user_id', 'uniq_referral_award_referred');
            $table->index(['review_status', 'created_at'], 'idx_referral_review_created');
        });
    }
};
