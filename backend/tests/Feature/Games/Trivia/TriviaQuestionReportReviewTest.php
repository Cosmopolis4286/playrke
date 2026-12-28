<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Models\TriviaQuestionReport;
use App\Models\BaseModel;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/** Revisión de reportes de preguntas: agrupa por pregunta, no revela quién reportó y solo la resuelve una persona. */
class TriviaQuestionReportReviewTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    private User $admin;

    private TriviaQuestion $bad;

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
        $this->admin = $this->userWithRole('admin');
        $this->bad = TriviaQuestion::create(['question_text' => '¿Mal planteada?', 'options' => ['A', 'B'], 'correct_option_index' => 0, 'is_active' => true]);
        $fine = TriviaQuestion::create(['question_text' => '¿Con un solo reporte?', 'options' => ['A', 'B'], 'correct_option_index' => 1, 'is_active' => true]);

        foreach ([['wrong_answer', 'La B es la correcta'], ['wrong_answer', null], ['unclear', 'No se entiende']] as [$reason, $note]) {
            $this->report($this->bad, $this->userWithRole('player'), $reason, $note);
        }
        $this->report($fine, $this->userWithRole('player'), 'outdated', null);
    }

    public function test_dismissing_moves_a_question_to_reviewed_without_touching_the_question() : void
    {
        $this->actingAs($this->admin)->post("/trivia-questions/reports/{$this->bad->id}/resolve")->assertRedirect();

        $this->assertTrue((bool) $this->bad->refresh()->is_active, 'descartar no desactiva la pregunta');
        $open = $this->actingAs($this->admin)->get('/trivia-questions/reports')->viewData('page')['props'];
        $this->assertSame(1, $open['counts']['open']);
        $this->assertSame(1, $open['counts']['resolved']);

        $resolved = $this->actingAs($this->admin)->get('/trivia-questions/reports?status=resolved')->viewData('page')['props'];
        $this->assertSame((string) $this->bad->id, (string) $resolved['items'][0]['id']);
    }

    public function test_it_groups_by_question_ordered_by_reports_and_never_shows_who_reported() : void
    {
        $page = $this->actingAs($this->admin)->get('/trivia-questions/reports')->assertOk()->viewData('page');
        $props = $page['props'];

        $this->assertSame('open', $props['status']);
        $this->assertSame(['open' => 2, 'resolved' => 0], $props['counts']);
        $this->assertSame([(string) $this->bad->id], [(string) $props['items'][0]['id']], 'la más reportada va primero');
        $this->assertSame(3, $props['items'][0]['total']);
        $this->assertSame(['wrong_answer' => 2, 'unclear' => 1], $props['items'][0]['reasons']);
        $this->assertCount(2, $props['items'][0]['notes']);
        $this->assertStringNotContainsString('user_id', json_encode($props));
    }

    public function test_players_cannot_open_or_resolve_reports() : void
    {
        $player = $this->userWithRole('player');

        $this->actingAs($player)->get('/trivia-questions/reports')->assertRedirect();
        $this->actingAs($player)->post("/trivia-questions/reports/{$this->bad->id}/resolve");
        $this->assertSame(3, TriviaQuestionReport::query()->where('question_id', $this->bad->id)->whereNull('resolved_at')->count());
    }

    public function test_the_question_bank_shows_how_many_questions_have_open_reports() : void
    {
        $props = $this->actingAs($this->admin)->get('/trivia-questions/room/all')->assertOk()->viewData('page')['props'];

        $this->assertSame(2, $props['openReports']);
    }

    private function report(TriviaQuestion $question, User $user, string $reason, ?string $note) : void
    {
        TriviaQuestionReport::create(['question_id' => (string) $question->id, 'user_id' => (string) $user->id, 'reason' => $reason, 'note' => $note]);
    }

    private function userWithRole(string $name) : User
    {
        $role = Role::where('name', $name)->where('guard_name', 'web')->first();
        if (! $role) {
            $role = new Role(['name' => $name, 'guard_name' => 'web', 'prefix' => strtoupper($name), 'type' => 'web', 'status' => true]);
            $role->id = (string) BaseModel::generateSnowflakeId();
            $role->save();
        }
        $user = User::factory()->create();
        $user->assignRole($name);

        return $user;
    }
}
