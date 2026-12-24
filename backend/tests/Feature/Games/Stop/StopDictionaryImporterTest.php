<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\Services\StopDictionaryImporter;
use App\Domains\Games\Stop\Services\StopWordNormalizer;
use Database\Seeders\StopDictionarySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StopDictionaryImporterTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp() : void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/stop-import-' . uniqid();
        mkdir("{$this->dir}/en", 0777, true);
        mkdir("{$this->dir}/es", 0777, true);
        StopCategory::create(['name' => 'Animal', 'name_es' => 'Animal', 'slug' => 'animal', 'difficulty' => 'normal', 'is_active' => true]);
    }

    protected function tearDown() : void
    {
        foreach (glob("{$this->dir}/*/*.txt") as $f) {
            unlink($f);
        }
        array_map('rmdir', glob("{$this->dir}/*"));
        rmdir($this->dir);
        parent::tearDown();
    }

    #[Test]
    public function it_adds_new_words_normalized_with_their_letter_and_language() : void
    {
        file_put_contents("{$this->dir}/en/animal.txt", "tiger\nSnow Leopard\n");
        file_put_contents("{$this->dir}/es/animal.txt", "león\nñandú\n");

        $result = app(StopDictionaryImporter::class)->import($this->dir);

        $this->assertSame(4, $result['added']);
        $this->assertSame('approved', StopWord::where('locale', 'en')->where('word', 'snow leopard')->value('status'));
        $this->assertSame('S', StopWord::where('locale', 'en')->where('word', 'snow leopard')->value('letter'));
        $this->assertSame(1, StopWord::where('locale', 'es')->where('word', 'leon')->count());
        $this->assertSame('Ñ', StopWord::where('locale', 'es')->where('word', 'ñandu')->value('letter'), 'la ñ se trata igual que en el resto del juego');
    }

    #[Test]
    public function it_discards_badly_formatted_lines_skips_unknown_categories_and_can_filter_by_language() : void
    {
        file_put_contents("{$this->dir}/en/animal.txt", "tiger\nhttp://x.example\n1234\n" . str_repeat('a', 90) . "\n\n");
        file_put_contents("{$this->dir}/en/planet.txt", "mars\n");
        file_put_contents("{$this->dir}/es/animal.txt", "gato\n");

        $result = app(StopDictionaryImporter::class)->import($this->dir, 'en');

        $this->assertSame(1, $result['added']);
        $this->assertSame(3, $result['invalid']);
        $this->assertSame(['planet'], $result['missing_categories']);
        $this->assertSame(0, StopWord::where('locale', 'es')->count(), 'solo se tocó el idioma pedido');
    }

    #[Test]
    public function it_never_touches_existing_words_even_rejected_pending_or_deleted_ones() : void
    {
        $animal = StopCategory::where('slug', 'animal')->firstOrFail();
        $mk = fn (string $word, array $extra = []) => StopWord::create(array_merge(['category_id' => $animal->id, 'locale' => 'en', 'word' => $word, 'letter' => strtoupper($word[0]), 'status' => 'approved'], $extra));
        $mk('cat', ['translation_es' => 'gato']);
        $mk('dog', ['status' => 'rejected', 'rejections_count' => 4]);
        $mk('eel', ['status' => 'pending']);
        $mk('fox')->delete();
        file_put_contents("{$this->dir}/en/animal.txt", "cat\ndog\neel\nfox\nowl\n");

        $result = app(StopDictionaryImporter::class)->import($this->dir);

        $this->assertSame(1, $result['added']);
        $this->assertSame(4, $result['existing']);
        $this->assertSame('gato', StopWord::where('word', 'cat')->value('translation_es'));
        $this->assertSame('rejected', StopWord::where('word', 'dog')->value('status'));
        $this->assertSame(4, StopWord::where('word', 'dog')->value('rejections_count'));
        $this->assertSame('pending', StopWord::where('word', 'eel')->value('status'));
        $this->assertNotNull(StopWord::withTrashed()->where('word', 'fox')->value('deleted_at'));
        $this->assertSame(0, StopWord::where('word', 'fox')->count(), 'una palabra borrada no se revive');
    }

    #[Test]
    public function running_it_twice_changes_nothing_and_a_dry_run_writes_nothing() : void
    {
        file_put_contents("{$this->dir}/en/animal.txt", "tiger\nlion\ntiger\n");

        $dry = app(StopDictionaryImporter::class)->import($this->dir, null, true);
        $this->assertSame(2, $dry['added'], 'la repetida del mismo archivo no cuenta dos veces');
        $this->assertSame(0, StopWord::count());

        app(StopDictionaryImporter::class)->import($this->dir);
        $again = app(StopDictionaryImporter::class)->import($this->dir);
        $this->assertSame(0, $again['added']);
        $this->assertSame(2, StopWord::count());
    }

    #[Test]
    public function the_bundled_word_files_are_well_formed_and_import_on_top_of_the_base_dictionary() : void
    {
        $root = base_path(StopDictionaryImporter::DEFAULT_DIRECTORY);
        (new StopDictionarySeeder)->run(); // base curada: el importador la respeta y suma

        $slugs = StopCategory::pluck('slug')->all();
        foreach (['en', 'es'] as $lang) {
            foreach (glob("{$root}/{$lang}/*.txt") as $file) {
                $this->assertContains(basename($file, '.txt'), $slugs, "{$lang}/" . basename($file) . ' no corresponde a ninguna categoría');
                $seen = [];
                foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                    $word = StopWordNormalizer::normalize($line);
                    $this->assertMatchesRegularExpression('/^[a-zñ][a-zñ0-9 -]{1,79}$/u', $word, "Línea inválida en {$lang}/" . basename($file) . ": {$line}");
                    $this->assertArrayNotHasKey($word, $seen, "Repetida en {$lang}/" . basename($file) . ": {$word}");
                    $seen[$word] = true;
                }
            }
        }

        $before = StopWord::count();
        $curated = StopWord::where('locale', 'en')->whereNotNull('translation_es')->count();
        $result = app(StopDictionaryImporter::class)->import();

        $this->assertSame([], $result['missing_categories']);
        $this->assertSame(0, $result['invalid']);
        $this->assertGreaterThan(1000, $result['added']);
        $this->assertSame($before + $result['added'], StopWord::count());
        $this->assertSame($curated, StopWord::where('locale', 'en')->whereNotNull('translation_es')->count(), 'las traducciones curadas siguen ahí');
        foreach (['en', 'es'] as $lang) {
            foreach (['animal', 'city', 'color', 'country', 'fruit', 'name', 'object', 'profession'] as $slug) {
                $this->assertGreaterThanOrEqual(40, StopWord::where('locale', $lang)->where('category_id', StopCategory::where('slug', $slug)->value('id'))->count(), "{$lang}/{$slug} con pocas palabras");
            }
        }
    }

    #[Test]
    public function the_command_reports_and_supports_dry_run() : void
    {
        file_put_contents("{$this->dir}/en/animal.txt", "tiger\n");

        $this->artisan('stop:import-dictionary', ['--path' => $this->dir, '--dry-run' => true])
            ->expectsOutputToContain('se añadirían 1 palabras')->assertSuccessful();
        $this->assertSame(0, StopWord::count());

        $this->artisan('stop:import-dictionary', ['--path' => $this->dir])->expectsOutputToContain('añadidas 1 palabras')->assertSuccessful();
        $this->assertSame(1, StopWord::count());
    }
}
