<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 2FA con TOTP (app autenticadora). El secreto y los códigos de recuperación se guardan CIFRADOS (casts en User).
 * is_two_factor_enabled ya existía: solo pasa a true al confirmar el primer código (two_factor_confirmed_at).
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::table('users', function(Blueprint $table) {
            $table->dropColumn(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']);
        });
    }

    public function up() : void
    {
        Schema::table('users', function(Blueprint $table) {
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
        });
    }
};
