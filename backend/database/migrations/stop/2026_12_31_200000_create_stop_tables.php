<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function down() : void
    {
        foreach (['stop_answers', 'stop_rounds', 'stop_players', 'stop_games', 'stop_rooms', 'stop_words', 'stop_categories'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    public function up() : void
    {
        Schema::create('stop_categories', function(Blueprint $table) {
            $table->snowflake('id')->primary();
            $table->string('name', 80);
            $table->string('slug', 80)->unique();
            $table->string('difficulty', 10)->default('normal'); // normal | hard
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        // Diccionario: palabra normalizada por categoría y su estado.
        Schema::create('stop_words', function(Blueprint $table) {
            $table->snowflake('id')->primary();
            $table->foreignSnowflake('category_id')->constrained('stop_categories')->cascadeOnDelete();
            $table->string('letter', 2);
            $table->string('word', 80);
            $table->string('status', 10)->default('approved'); // approved | rejected
            $table->unsignedInteger('approvals_count')->default(0);
            $table->unsignedInteger('rejections_count')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['category_id', 'word']);
            $table->index(['category_id', 'letter']);
        });

        Schema::create('stop_rooms', function(Blueprint $table) {
            $table->snowflake('id')->primary();
            $table->string('code', 12)->unique();
            $table->string('title', 120);
            $table->foreignSnowflake('host_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 15)->default('waiting'); // waiting | playing | finished | cancelled
            $table->string('visibility', 10)->default('public'); // public | private
            $table->unsignedSmallInteger('max_players')->default(20);
            $table->unsignedTinyInteger('rounds_count')->default(5);
            $table->unsignedTinyInteger('categories_per_round')->default(6);
            $table->unsignedSmallInteger('round_seconds')->default(60);
            $table->unsignedTinyInteger('grace_seconds')->default(5);
            $table->boolean('hard_letters')->default(false);
            $table->json('scoring')->nullable(); // sobrescribe config('stop.scoring')
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'visibility']);
        });

        Schema::create('stop_games', function(Blueprint $table) {
            $table->snowflake('id')->primary();
            $table->foreignSnowflake('room_id')->constrained('stop_rooms')->cascadeOnDelete();
            $table->string('status', 15)->default('waiting');
            $table->unsignedTinyInteger('current_round')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('room_id');
        });

        Schema::create('stop_players', function(Blueprint $table) {
            $table->snowflake('id')->primary();
            $table->foreignSnowflake('game_id')->constrained('stop_games')->cascadeOnDelete();
            $table->foreignSnowflake('user_id')->constrained('users')->cascadeOnDelete();
            $table->integer('total_score')->default(0); // con signo: la penalización de STOP puede restar
            $table->unsignedSmallInteger('position')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['game_id', 'user_id']);
        });

        Schema::create('stop_rounds', function(Blueprint $table) {
            $table->snowflake('id')->primary();
            $table->foreignSnowflake('game_id')->constrained('stop_games')->cascadeOnDelete();
            $table->unsignedTinyInteger('number');
            $table->string('letter', 2);
            $table->json('category_ids');
            $table->string('status', 10)->default('open'); // open | stopped | closed
            $table->timestamp('started_at'); // fin de la cuenta regresiva: desde aquí se aceptan respuestas
            $table->timestamp('ends_at'); // fin del reloj de la ronda
            $table->foreignSnowflake('stopped_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('stopped_at')->nullable();
            $table->timestamp('grace_ends_at')->nullable();
            $table->smallInteger('stop_adjustment')->default(0); // bonus (+) o penalización (−) del jugador que pulsó STOP
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['game_id', 'number']);
        });

        Schema::create('stop_answers', function(Blueprint $table) {
            $table->snowflake('id')->primary();
            $table->foreignSnowflake('round_id')->constrained('stop_rounds')->cascadeOnDelete();
            $table->foreignSnowflake('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignSnowflake('category_id')->constrained('stop_categories')->cascadeOnDelete();
            $table->string('raw', 80);
            $table->string('normalized', 80);
            $table->string('status', 15)->default('pending'); // pending | valid | invalid | pending_review
            $table->string('reason', 30)->nullable();
            $table->integer('points')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['round_id', 'user_id', 'category_id']);
        });
    }
};
