<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Services\TriviaQuestionValidator;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Una pregunta injugable (índice fuera de rango, opciones iguales) o repetida no debe entrar al banco por ninguna vía. */
class TriviaQuestionIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private static int $idCounter = 0;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    private User $admin;

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
        $role = Role::where('name', 'admin')->where('guard_name', 'web')->first();
        if (! $role) {
            $role = new Role(['name' => 'admin', 'guard_name' => 'web', 'prefix' => 'ADMIN', 'type' => 'web', 'status' => true]);
            $role->id = (string) (600000000000000000 + (++self::$idCounter));
            $role->save();
            $role = $role->refresh();
        }
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    #[Test]
    public function import_rejects_the_whole_file_with_the_row_of_each_problem_and_imports_nothing() : void
    {
        $res = $this->actingAs($this->admin)->post('/trivia-questions/room/all/import', ['questions' => [
            $this->q('¿Buena?', ['A', 'B', 'C', 'D'], 1),
            $this->q('¿Injugable?', ['A', 'B'], 3),
            $this->q('¿Opciones iguales?', ['Sí', 'sí', 'No'], 0),
        ]]);

        $res->assertSessionHasErrors('questions');
        $messages = session('errors')->get('questions');
        $this->assertStringContainsString('Fila 2', implode(' ', $messages));
        $this->assertStringContainsString('Fila 3', implode(' ', $messages));
        $this->assertSame(0, TriviaQuestion::query()->count());
    }

    #[Test]
    public function import_skips_questions_already_in_the_bank_or_repeated_in_the_file() : void
    {
        TriviaQuestion::create(['question_text' => '¿Capital de Francia?', 'options' => ['París', 'Lyon'], 'correct_option_index' => 0, 'is_active' => true]);

        $res = $this->actingAs($this->admin)->post('/trivia-questions/room/all/import', ['questions' => [
            $this->q('  ¿capital de FRANCIA?  ', ['París', 'Lyon'], 0),
            $this->q('¿Capital de Italia?', ['Roma', 'Milán'], 0),
            $this->q('¿capital de italia?', ['Roma', 'Milán'], 0),
        ]]);

        $res->assertSessionHasNoErrors();
        $this->assertSame(2, TriviaQuestion::query()->count());
        $this->assertStringContainsString('Se omitieron 2 repetidas', session('flash')['message']);
    }

    #[Test]
    public function points_are_no_longer_required_and_an_edit_keeps_the_stored_value() : void
    {
        $payload = ['question_text' => '¿Sin puntos?', 'options' => ['Sí', 'No'], 'correct_option_index' => 0, 'time_limit_seconds' => 15, 'difficulty' => 'easy', 'is_active' => true];

        $this->actingAs($this->admin)->post('/trivia-questions/room/all', $payload)->assertSessionHasNoErrors();
        $question = TriviaQuestion::query()->firstOrFail();
        $this->assertSame(100, (int) $question->points);

        $question->update(['points' => 250]);
        $this->actingAs($this->admin)->put("/trivia-questions/room/all/{$question->id}", $payload)->assertSessionHasNoErrors();
        $this->assertSame(250, (int) $question->refresh()->points, 'editar sin puntos no pisa el valor guardado');
    }

    #[Test]
    public function store_and_update_apply_the_same_rules_and_update_may_keep_its_own_text() : void
    {
        $payload = fn (array $over = []) => $over + ['question_text' => '¿Color del cielo?', 'options' => ['Azul', 'Rojo'], 'correct_option_index' => 0, 'time_limit_seconds' => 15, 'points' => 100, 'difficulty' => 'easy', 'is_active' => true];

        $this->actingAs($this->admin)->post('/trivia-questions/room/all', $payload())->assertSessionHasNoErrors();
        $this->assertSame(1, TriviaQuestion::query()->count());

        $this->actingAs($this->admin)->post('/trivia-questions/room/all', $payload())->assertSessionHasErrors('question_text');
        $this->actingAs($this->admin)->post('/trivia-questions/room/all', $payload(['question_text' => 'Otra', 'options' => ['Sí', 'sí']]))->assertSessionHasErrors('options');
        $this->assertSame(1, TriviaQuestion::query()->count());

        $existing = TriviaQuestion::query()->firstOrFail();
        $this->actingAs($this->admin)->put("/trivia-questions/room/all/{$existing->id}", $payload(['difficulty' => 'hard']))->assertSessionHasNoErrors();
        $this->assertSame('hard', $existing->refresh()->difficulty);
    }

    #[Test]
    public function the_validator_flags_unplayable_questions() : void
    {
        $this->assertSame([], TriviaQuestionValidator::problems(['A', 'B', 'C', 'D'], 3));
        $this->assertNotEmpty(TriviaQuestionValidator::problems(['A', 'B'], 3), 'índice fuera de rango');
        $this->assertNotEmpty(TriviaQuestionValidator::problems(['Madrid', ' madrid ', 'Roma'], 0), 'opciones repetidas aunque cambien mayúsculas o espacios');
        $this->assertNotEmpty(TriviaQuestionValidator::problems(['A', '  '], 0), 'opción vacía');
        $this->assertSame('hola mundo', TriviaQuestionValidator::normalize('  Hola   MUNDO '));
    }

    /** @param list<string> $options */
    private function q(string $text, array $options, int $correct) : array
    {
        return ['question_text' => $text, 'options' => $options, 'correct_option_index' => $correct];
    }
}
