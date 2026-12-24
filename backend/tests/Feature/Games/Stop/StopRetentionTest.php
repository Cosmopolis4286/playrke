<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopAnswerReport;
use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Models\StopWord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Retención: borra lo viejo y terminado (con todo lo colgado de la sala) y respeta lo vivo. */
class StopRetentionTest extends TestCase
{
    use RefreshDatabase;

    private StopCategory $category;

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.retention.games_days' => 90, 'stop.retention.pending_words_days' => 60, 'stop.retention.chunk' => 500]);
        $this->category = StopCategory::create(['name' => 'Animal', 'slug' => 'animal-' . Str::random(4)]);
    }

    #[Test]
    public function a_dry_run_reports_without_deleting_and_each_run_is_limited_to_the_chunk() : void
    {
        config(['stop.retention.chunk' => 2]);
        $this->room('finished', daysOld: 100);
        $this->room('finished', daysOld: 100);
        $this->room('finished', daysOld: 100);

        $this->artisan('stop:prune', ['--dry-run' => true])->expectsOutputToContain('se borrarían 2 salas')->assertExitCode(0);
        $this->assertSame(3, StopRoom::count());

        $this->artisan('stop:prune')->assertExitCode(0);
        $this->assertSame(1, StopRoom::count());
        $this->artisan('stop:prune')->assertExitCode(0);
        $this->assertSame(0, StopRoom::count());
    }

    #[Test]
    public function old_finished_and_cancelled_rooms_are_deleted_with_everything_under_them() : void
    {
        $finished = $this->room('finished', daysOld: 100);
        $cancelled = $this->room('cancelled', daysOld: 91);

        $this->artisan('stop:prune')->assertExitCode(0);

        foreach ([$finished, $cancelled] as $game) {
            $this->assertNull(StopGame::withTrashed()->find($game->id));
            $this->assertSame(0, StopPlayer::withTrashed()->where('game_id', $game->id)->count());
            $this->assertSame(0, StopRound::withTrashed()->where('game_id', $game->id)->count());
        }
        $this->assertSame(0, StopAnswer::withTrashed()->count());
        $this->assertSame(0, StopAnswerReport::withTrashed()->count());
        $this->assertSame(0, StopRoom::withTrashed()->count());
    }

    #[Test]
    public function only_old_pending_words_nobody_voted_are_deleted() : void
    {
        $oldIgnored = $this->word('viejaa', 'pending', 70);
        $oldVoted = $this->word('votada', 'pending', 70, approvals: 1);
        $recent = $this->word('nueva', 'pending', 5);
        $oldApproved = $this->word('perro', 'approved', 300);
        $oldRejected = $this->word('xxzzy', 'rejected', 300);

        $this->artisan('stop:prune')->assertExitCode(0);

        $this->assertNull(StopWord::find($oldIgnored->id));
        foreach ([$oldVoted, $recent, $oldApproved, $oldRejected] as $word) {
            $this->assertNotNull(StopWord::find($word->id));
        }
    }

    #[Test]
    public function recent_rooms_and_rooms_still_in_play_are_kept() : void
    {
        $recent = $this->room('finished', daysOld: 10);
        $waiting = $this->room('waiting', daysOld: 200);
        $playing = $this->room('playing', daysOld: 200);

        $this->artisan('stop:prune')->assertExitCode(0);

        foreach ([$recent, $waiting, $playing] as $game) {
            $this->assertNotNull(StopGame::find($game->id));
        }
        $this->assertSame(3, StopAnswer::count());
    }

    #[Test]
    public function soft_deleted_old_rooms_are_also_purged() : void
    {
        $game = $this->room('finished', daysOld: 120);
        StopRoom::findOrFail($game->room_id)->delete();
        // Borrar toca updated_at: se vuelve a envejecer para simular una sala borrada hace meses.
        DB::table('stop_rooms')->where('id', $game->room_id)->update(['updated_at' => now()->subDays(120)]);

        $this->artisan('stop:prune')->assertExitCode(0);

        $this->assertSame(0, StopRoom::withTrashed()->count());
    }

    #[Test]
    public function the_command_is_registered_in_the_scheduled_command_panel_seed() : void
    {
        $this->assertStringContainsString("'command' => 'stop:prune'", (string) file_get_contents(database_path('seeders/ScheduledCommandSeeder.php')));
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function room(string $status, int $daysOld) : StopGame
    {
        $host = User::factory()->create();
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => 'Sala', 'host_id' => $host->id, 'locale' => 'en', 'visibility' => 'public',
            'status' => $status, 'max_players' => 20, 'rounds_count' => 3, 'categories_per_round' => 3, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
        $game = StopGame::create(['room_id' => $room->id, 'status' => $status]);
        StopPlayer::create(['game_id' => $game->id, 'user_id' => $host->id]);
        $round = StopRound::create([
            'game_id' => $game->id, 'number' => 1, 'letter' => 'A', 'category_ids' => [(string) $this->category->id], 'status' => 'closed',
            'started_at' => now(), 'ends_at' => now()->addMinute(),
        ]);
        $answer = StopAnswer::create(['round_id' => $round->id, 'user_id' => $host->id, 'category_id' => $this->category->id, 'raw' => 'Ant', 'normalized' => 'ant', 'status' => 'valid', 'points' => 100]);
        StopAnswerReport::create(['answer_id' => $answer->id, 'round_id' => $round->id, 'game_id' => $game->id, 'reporter_id' => User::factory()->create()->id, 'reason' => 'spam']);

        // updated_at a mano: el modelo lo sobrescribiría al guardar.
        DB::table('stop_rooms')->where('id', $room->id)->update(['updated_at' => now()->subDays($daysOld)]);

        return $game;
    }

    private function word(string $text, string $status, int $daysOld, int $approvals = 0) : StopWord
    {
        $word = StopWord::create([
            'category_id' => $this->category->id, 'locale' => 'en', 'word' => $text, 'letter' => strtoupper($text[0]),
            'status' => $status, 'approvals_count' => $approvals,
        ]);
        DB::table('stop_words')->where('id', $word->id)->update(['created_at' => now()->subDays($daysOld)]);

        return $word;
    }
}
