<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Models\Currency;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Parámetros de Trivia PvP que el administrador puede cambiar sin desplegar (encendido, comisión, mesas, entradas,
 * reparto y preguntas). Lo guardado en base de datos pisa a `config('trivia.pvp')`, que sigue siendo el valor por
 * defecto. Un cambio solo afecta a las mesas que se arman después: las ya armadas conservan lo que se cobró. Cada cambio
 * deja su antes y después en `trivia_pvp_setting_changes`, porque estos valores mueven dinero.
 */
final class TriviaPvpSettings
{
    private const CACHE_KEY = 'trivia:pvp:settings';
    private const CACHE_SECONDS = 60;

    /** Valores efectivos: los guardados sobre los de configuración. @return array<string, mixed> */
    public function all() : array
    {
        // Solo se guarda en caché lo guardado en base de datos: los valores por defecto salen siempre de la configuración.
        return array_replace($this->defaults(), Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => $this->stored()));
    }

    /** Valores de `config('trivia.pvp')` (los que rigen mientras nadie guarde nada). @return array<string, mixed> */
    public function defaults() : array
    {
        $payouts = [];
        foreach ((array) config('trivia.pvp.payouts', []) as $size => $shares) {
            $payouts[(string) $size] = array_values(array_map('floatval', (array) $shares));
        }

        $entries = [];
        foreach ((array) config('trivia.pvp.entries', []) as $iso => $amounts) {
            $entries[(string) $iso] = array_values(array_map('floatval', (array) $amounts));
        }

        return [
            'enabled' => (bool) config('trivia.pvp.enabled'),
            'rake_percent' => (float) config('trivia.pvp.rake_percent', 10),
            'sizes' => array_values(array_map('intval', (array) config('trivia.pvp.sizes', []))),
            'entries' => $entries,
            'payouts' => $payouts,
            'questions' => (int) config('trivia.pvp.questions', 7),
            'seconds_per_question' => (int) config('trivia.pvp.seconds_per_question', 15),
        ];
    }

    /** ¿Hay valores guardados que pisen la configuración? */
    public function hasOverrides() : bool
    {
        return $this->stored() !== [];
    }

    /**
     * Últimos cambios (quién, cuándo, qué había antes y después). Solo el nombre de usuario de quien cambió.
     *
     * @return list<array{at: string, user: ?string, before: array<string, mixed>, after: array<string, mixed>}>
     */
    public function history(int $limit = 10) : array
    {
        try {
            $rows = $this->db()->table('trivia_pvp_setting_changes')->orderByDesc('id')->limit($limit)->get();
            $names = DB::table('users')->whereIn('id', $rows->pluck('user_id')->filter()->unique()->all())->pluck('username', 'id');

            return $rows->map(fn ($r) => [
                'at' => (string) $r->created_at,
                'user' => $r->user_id !== null ? ($names[$r->user_id] ?? null) : null,
                'before' => (array) json_decode((string) $r->before, true),
                'after' => (array) json_decode((string) $r->after, true),
            ])->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** Quita los valores guardados: vuelve a regir la configuración del servidor. */
    public function reset(string $userId) : void
    {
        $before = $this->all();
        $this->db()->table('trivia_pvp_settings')->where('key', 'pvp')->delete();
        $this->record($userId, $before, $this->defaults());
        Cache::forget(self::CACHE_KEY);
        $this->expireSearchesIfTermsChanged($before, $this->defaults());
    }

    /**
     * Valida y guarda. Devuelve los errores por campo (vacío si se guardó).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, list<string>>
     */
    public function save(array $input, string $userId) : array
    {
        $current = $this->all();
        $input['payouts'] = $this->normalisePayouts((array) ($input['payouts'] ?? []));
        $errors = $this->validate($input, $current);
        if ($errors !== []) {
            return $errors;
        }

        $clean = [
            'enabled' => (bool) $input['enabled'],
            'rake_percent' => round((float) $input['rake_percent'], 2),
            'sizes' => collect($input['sizes'])->map(fn ($s) => (int) $s)->unique()->sort()->values()->all(),
            'entries' => collect($input['entries'])->map(fn ($list) => collect($list)->map(fn ($a) => round((float) $a, 8))->unique()->sort()->values()->all())->all(),
            'payouts' => collect($input['sizes'])->mapWithKeys(fn ($s) => [(string) (int) $s => array_map('floatval', $input['payouts'][(string) (int) $s])])->all(),
            'questions' => (int) $input['questions'],
            'seconds_per_question' => (int) $input['seconds_per_question'],
        ];

        $this->db()->transaction(function() use ($clean, $current, $userId) : void {
            $this->db()->table('trivia_pvp_settings')->upsert(
                [['key' => 'pvp', 'value' => json_encode($clean), 'updated_by' => $userId, 'updated_at' => now()]],
                ['key'],
                ['value', 'updated_by', 'updated_at'],
            );
            $this->record($userId, $current, $clean);
        });
        Cache::forget(self::CACHE_KEY);
        $this->expireSearchesIfTermsChanged($current, $clean);

        Log::info('[TriviaPvp] Configuración cambiada', ['user_id' => $userId, 'enabled' => $clean['enabled'], 'rake_percent' => $clean['rake_percent']]);

        return [];
    }

    private function db() : \Illuminate\Database\Connection
    {
        return DB::connection('pgsql_trivia');
    }

    /**
     * El jugador que busca aceptó las condiciones que vio (comisión, premio, mesas y entradas). Si el administrador las
     * cambia o apaga el PvP, las búsquedas abiertas vencen para que nadie pague con condiciones distintas a las que
     * aceptó. No hay dinero en juego en ellas (se cobra al emparejar); las mesas ya reclamadas siguen con lo que se creó.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function expireSearchesIfTermsChanged(array $before, array $after) : void
    {
        $terms = ['enabled', 'rake_percent', 'sizes', 'entries', 'payouts'];
        foreach ($terms as $key) {
            if (($before[$key] ?? null) != ($after[$key] ?? null)) {
                $this->db()->table('trivia_pvp_tickets')->where('status', 'searching')->update(['status' => 'expired', 'closed_at' => now()]);

                return;
            }
        }
    }

    /** Las claves de reparto llegan como texto ("2") o número: se unifican como texto. @param array<int|string, mixed> $payouts */
    private function normalisePayouts(array $payouts) : array
    {
        $out = [];
        foreach ($payouts as $size => $shares) {
            $out[(string) $size] = is_array($shares) ? array_values($shares) : [];
        }

        return $out;
    }

    private function record(string $userId, array $before, array $after) : void
    {
        $this->db()->table('trivia_pvp_setting_changes')->insert([
            'user_id' => $userId,
            'before' => json_encode($before),
            'after' => json_encode($after),
            'created_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function stored() : array
    {
        try {
            $raw = $this->db()->table('trivia_pvp_settings')->where('key', 'pvp')->value('value');
        } catch (Throwable) {
            return []; // tabla aún sin migrar: rige la configuración
        }

        return is_string($raw) ? (array) json_decode($raw, true) : [];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $current
     *
     * @return array<string, list<string>>
     */
    private function validate(array $input, array $current) : array
    {
        $activeIsos = Currency::query()->where('status', 'ACTIVE')->pluck('iso_code')->map(fn ($c) => (string) $c)->all();

        $validator = Validator::make($input, [
            'enabled' => ['required', 'boolean'],
            'legal_confirmed' => ['nullable', 'boolean'],
            'rake_percent' => ['required', 'numeric', 'min:0', 'max:30'],
            'sizes' => ['required', 'array', 'min:1', 'max:10'],
            'sizes.*' => ['integer', 'between:2,50', 'distinct'],
            'entries' => ['required', 'array', 'min:1', 'max:5'],
            'entries.*' => ['array', 'min:1', 'max:12'],
            'entries.*.*' => ['numeric', 'gt:0', 'max:10000', 'distinct'],
            'questions' => ['required', 'integer', 'between:3,20'],
            'seconds_per_question' => ['required', 'integer', 'between:5,60'],
        ], [], [
            'rake_percent' => 'comisión', 'sizes' => 'tamaños de mesa', 'entries' => 'entradas', 'questions' => 'preguntas', 'seconds_per_question' => 'segundos por pregunta',
        ]);

        $validator->after(function($v) use ($input, $current, $activeIsos) : void {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            foreach (array_keys($input['entries']) as $iso) {
                if (! in_array((string) $iso, $activeIsos, true)) {
                    $v->errors()->add('entries', "La moneda {$iso} no existe o no está activa.");
                }
            }

            foreach ($input['sizes'] as $size) {
                $shares = $input['payouts'][(string) (int) $size] ?? null;
                if (! is_array($shares) || $shares === []) {
                    $v->errors()->add('payouts', "Falta el reparto de la mesa de {$size}.");

                    continue;
                }
                if (count($shares) > (int) $size - 1) {
                    $v->errors()->add('payouts', "En una mesa de {$size} no pueden cobrar más de " . ((int) $size - 1) . ' puestos.');
                }
                foreach ($shares as $i => $share) {
                    if (! is_numeric($share) || (float) $share <= 0) {
                        $v->errors()->add('payouts', "Reparto de la mesa de {$size}: cada puesto debe ser un porcentaje mayor que 0.");

                        break;
                    }
                    if ($i > 0 && (float) $share > (float) $shares[$i - 1] + 0.00001) {
                        $v->errors()->add('payouts', "Reparto de la mesa de {$size}: un puesto no puede cobrar más que el anterior.");

                        break;
                    }
                }
                if (abs(array_sum(array_map('floatval', $shares)) - 100) > 0.01) {
                    $v->errors()->add('payouts', "El reparto de la mesa de {$size} debe sumar 100 % (suma " . round(array_sum(array_map('floatval', $shares)), 2) . ' %).');
                }
            }

            // Encender el dinero real exige confirmar la revisión legal y tener preguntas de sobra.
            if ((bool) $input['enabled'] && ! (bool) $current['enabled']) {
                if (! (bool) ($input['legal_confirmed'] ?? false)) {
                    $v->errors()->add('legal_confirmed', 'Para activar las partidas PvP con dinero real confirma que se hizo la revisión legal de cada país.');
                }
                if (TriviaQuestion::query()->where('is_active', true)->count() < (int) $input['questions'] * 3) {
                    $v->errors()->add('questions', 'El banco tiene muy pocas preguntas activas para esa cantidad por partida.');
                }
            }
        });

        return $validator->errors()->toArray();
    }
}
