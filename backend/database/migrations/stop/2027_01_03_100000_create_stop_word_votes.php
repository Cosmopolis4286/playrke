<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Votos de jugadores sobre palabras desconocidas (una por jugador y palabra). */
return new class extends Migration
{
    public function down() : void
    {
        Schema::dropIfExists('stop_word_votes');
    }

    public function up() : void
    {
        Schema::create('stop_word_votes', function(Blueprint $table) {
            $table->snowflake('id')->primary();
            $table->foreignSnowflake('word_id')->constrained('stop_words')->cascadeOnDelete();
            $table->foreignSnowflake('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('vote', 10); // approve | reject
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['word_id', 'user_id']);
        });
    }
};
