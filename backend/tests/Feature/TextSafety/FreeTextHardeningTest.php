<?php

declare(strict_types=1);

namespace Tests\Feature\TextSafety;

use App\Http\Middleware\NormalizeFreeText;
use App\Models\User;
use App\Rules\SafeUsername;
use App\Services\NotificationService;
use App\Support\HtmlSanitizer;
use App\Support\SafeText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class FreeTextHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_legacy_username_can_keep_editing_the_profile_but_cannot_change_to_a_bad_one() : void
    {
        $user = User::factory()->create(['username' => 'Juan Perez']);
        $payload = ['first_name' => 'Juan', 'last_name' => 'P', 'username' => 'Juan Perez', 'email' => $user->email, 'bio' => 'nueva'];

        $this->actingAs($user)->putJson(route('profile.api.update'), $payload)->assertOk();
        $this->assertSame('nueva', $user->refresh()->bio);

        $this->actingAs($user)->putJson(route('profile.api.update'), ['username' => 'otro nombre'] + $payload)->assertStatus(422)->assertJsonValidationErrors('username');
        $this->actingAs($user)->putJson(route('profile.api.update'), ['username' => 'nuevo_nombre'] + $payload)->assertOk();
        $this->assertSame('nuevo_nombre', $user->refresh()->username);
    }

    public function test_csv_values_that_start_like_a_formula_are_neutralised_but_numbers_are_not() : void
    {
        $this->assertSame("'=HYPERLINK(\"http://x\")", SafeText::csv('=HYPERLINK("http://x")'));
        $this->assertSame("'@SUM(A1)", SafeText::csv('@SUM(A1)'));
        $this->assertSame("'+cmd|x", SafeText::csv('+cmd|x'));
        $this->assertSame('-12.50', SafeText::csv('-12.50'));
        $this->assertSame('+584121234567', SafeText::csv('+584121234567'));
        $this->assertSame('normal', SafeText::csv('normal'));
        $this->assertSame(5, SafeText::csv(5));
        $this->assertNull(SafeText::csv(null));
    }

    public function test_every_csv_writer_goes_through_the_safe_helper() : void
    {
        $offenders = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path())) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php' && ! str_ends_with($file->getPathname(), 'Support/SafeText.php')
                && preg_match('/(?<![\w:>])fputcsv\(/', file_get_contents($file->getPathname()))) {
                $offenders[] = $file->getPathname();
            }
        }

        $this->assertSame([], $offenders, 'Usa \App\Support\SafeText::putCsv() en vez de fputcsv().');
    }

    // ── B: texto normalizado, username y Markdown ─────────────────────────

    public function test_invisible_and_direction_characters_are_removed_but_emoji_sequences_survive() : void
    {
        $this->assertSame('Admin', SafeText::clean("Ad\u{200B}mi\u{202E}n"));
        $this->assertSame('ab', SafeText::clean("a\u{0000}\u{0007}b"));
        $this->assertSame("línea1\nlínea2\tok", SafeText::clean("línea1\nlínea2\tok"));
        $family = "👨\u{200D}👩\u{200D}👧";
        $this->assertSame($family, SafeText::clean($family));
    }

    public function test_markdown_in_a_username_cannot_inject_links_in_a_mail_table() : void
    {
        $escaped = SafeText::markdown('[ver](http://evil.example) | **x**');

        $this->assertStringNotContainsString('](', str_replace('\\](', '', $escaped));
        $this->assertStringContainsString('\\[ver\\]\\(http', $escaped);
        $this->assertStringContainsString('\\|', $escaped);
    }

    // ── C: tope en notificaciones y métricas ──────────────────────────────

    public function test_notification_data_texts_are_capped_and_cleaned() : void
    {
        $user = User::factory()->create();
        config(['text.notification_data_string_max' => 50]);

        $n = app(NotificationService::class)->create((string) $user->id, 'general', 'Título', 'Mensaje', [
            'note' => str_repeat('x', 400) . "\u{202E}", 'nested' => ['deep' => str_repeat('y', 400)], 'n' => 7,
        ]);

        $this->assertSame(50, mb_strlen($n->data['note']));
        $this->assertSame(50, mb_strlen($n->data['nested']['deep']));
        $this->assertSame(7, $n->data['n']);
    }

    // ── A: HTML y CSV ─────────────────────────────────────────────────────

    public function test_rules_html_keeps_formatting_and_drops_active_content() : void
    {
        $dirty = '<p>Hola <strong>mundo</strong></p><script>alert(1)</script><img src=x onerror=alert(1)>'
            . '<a href="javascript:alert(1)">a</a><a href="java&#9;script:alert(1)">b</a>'
            . '<svg><a xlink:href="javascript:alert(1)"><text>c</text></a></svg>'
            . '<meta http-equiv="refresh" content="0;url=https://evil.example"><base href="https://evil.example/">'
            . '<div style="position:fixed;inset:0">Inicia sesión</div><button formaction="https://evil.example">x</button>'
            . '<iframe src="https://evil.example"></iframe>';

        $clean = strtolower(HtmlSanitizer::rich($dirty));

        $this->assertStringContainsString('<strong>mundo</strong>', $clean);
        foreach (['<script', 'onerror', 'javascript', 'java&#9;', 'xlink', '<svg', '<meta', '<base', 'position', 'formaction', '<iframe', 'evil.example'] as $bad) {
            $this->assertStringNotContainsString($bad, $clean, $bad);
        }
    }

    public function test_saving_the_hero_title_sanitises_it_but_other_sections_keep_their_text() : void
    {
        $service = app(\App\Services\Content\LandingSectionCrudService::class);
        $hero = \App\Models\Content\LandingSection::create(['section_key' => 'hero', 'label' => 'Hero', 'content' => ['title' => 'x'], 'sort_order' => 1, 'status' => true]);
        $salas = \App\Models\Content\LandingSection::create(['section_key' => 'salas', 'label' => 'Salas', 'content' => ['title' => 'x'], 'sort_order' => 2, 'status' => true]);

        $service->updateContent($hero, new \App\DTOs\Content\LandingSectionDTO(['title' => 'Gana<script>alert(1)</script> <em>ya</em>']));
        $service->updateContent($salas, new \App\DTOs\Content\LandingSectionDTO(['title' => 'Salas & premios']));

        $this->assertSame('Gana <em>ya</em>', $hero->refresh()->content['title']);
        $this->assertSame('Salas & premios', $salas->refresh()->content['title']);
    }

    public function test_the_exported_csv_neutralises_a_formula_in_a_name() : void
    {
        $h = fopen('php://memory', 'w+');
        SafeText::putCsv($h, ['=1+1', 'ok', '-3']);
        rewind($h);

        $this->assertSame("'=1+1,ok,-3", trim((string) stream_get_contents($h)));
    }

    public function test_the_landing_title_only_allows_inline_formatting() : void
    {
        $clean = HtmlSanitizer::inline('Juega.<br/><em>Gana</em><div style="x">z</div><script>1</script><a href="https://e.example">l</a>');

        $this->assertStringContainsString('<br />', $clean);
        $this->assertStringContainsString('<em>Gana</em>', $clean);
        foreach (['<div', '<script', '<a ', 'style'] as $bad) {
            $this->assertStringNotContainsString($bad, $clean, $bad);
        }
    }

    public function test_the_middleware_cleans_incoming_text_and_counts_it_without_storing_the_value() : void
    {
        Cache::forget(NormalizeFreeText::COUNTER_PREFIX . now()->format('Y-m-d'));
        $user = User::factory()->create(['username' => 'juan_perez']);

        $this->actingAs($user)->putJson(route('profile.api.update'), [
            'first_name' => "Ju\u{202E}an", 'last_name' => 'Perez', 'username' => 'juan_perez', 'email' => $user->email,
            'bio' => "hola\u{200B} mundo",
        ])->assertOk();

        $user->refresh();
        $this->assertSame('Juan', $user->first_name);
        $this->assertSame('hola mundo', $user->bio);
        $this->assertSame(1, (int) Cache::get(NormalizeFreeText::COUNTER_PREFIX . now()->format('Y-m-d')));
    }

    public function test_the_text_safety_overview_has_only_counts_and_usernames() : void
    {
        User::factory()->create(['username' => 'bueno_1']);
        $bad = User::factory()->create(['username' => 'Nombre Malo', 'email' => 'secreto@example.com', 'first_name' => 'Persona']);
        Cache::put(NormalizeFreeText::COUNTER_PREFIX . now()->format('Y-m-d'), 3, 60);

        $admin = User::factory()->create(['username' => 'staff_1']);
        Permission::firstOrCreate(['name' => 'users.view', 'guard_name' => 'web']);
        $admin->givePermissionTo('users.view');

        $res = $this->actingAs($admin)->getJson('/admin/text-safety/overview')->assertOk();

        $this->assertSame(1, $res->json('usernames.non_compliant'));
        $this->assertSame(['Nombre Malo'], $res->json('usernames.sample'));
        $this->assertSame(3, collect($res->json('normalized_by_day'))->last()['normalized']);
        $this->assertStringNotContainsString($bad->email, $res->getContent());
        $this->assertStringNotContainsString('Persona', $res->getContent());

        $this->actingAs(User::factory()->create())->getJson('/admin/text-safety/overview')->assertForbidden();
    }

    public function test_the_username_rule_accepts_plain_names_and_rejects_lookalikes() : void
    {
        foreach (['juan', 'Juan_Perez-9', 'a.b.c', 'abc'] as $ok) {
            $this->assertTrue(Validator::make(['u' => $ok], ['u' => [new SafeUsername]])->passes(), $ok);
        }
        foreach (['ab', str_repeat('a', 31), 'juan perez', '<b>x</b>', 'аdmin' /* a cirílica */, "admin\u{202E}", '_juan', 'ñandú', 'juan@x.com'] as $bad) {
            $this->assertFalse(Validator::make(['u' => $bad], ['u' => [new SafeUsername]])->passes(), $bad);
        }
    }
}
