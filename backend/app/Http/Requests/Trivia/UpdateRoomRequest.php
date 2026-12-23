<?php

declare(strict_types=1);

namespace App\Http\Requests\Trivia;

use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateRoomRequest extends FormRequest
{
    public function authorize() : bool
    {
        return true;
    }

    public function messages() : array
    {
        return [
            'title.required' => 'El título es obligatorio.',
            'title.max' => 'El título no puede exceder 255 caracteres.',
            'description.max' => 'La descripción no puede exceder 1000 caracteres.',
            'category.max' => 'La categoría no puede exceder 50 caracteres.',
            'max_players.required' => 'Debes indicar el máximo de jugadores.',
            'max_players.min' => 'La sala debe permitir al menos 2 jugadores.',
            'max_players.max' => 'Máximo 500 jugadores permitidos.',
            'entry_currency_id.exists' => 'La moneda de entrada seleccionada no es válida.',
            'fee_by_currency.*.numeric' => 'El precio de entrada debe ser un número.',
            'fee_by_currency.*.min' => 'El precio de entrada debe ser mayor a 0.',
            'prize_type.in' => 'El tipo de premio debe ser "fijo" o "acumulado".',
            'prize_amount.numeric' => 'El monto del premio debe ser un número.',
            'prize_amount.min' => 'El monto del premio no puede ser negativo.',
            'prize_currency_id.exists' => 'La moneda del premio seleccionada no es válida.',
            'prize_model.in' => 'El modelo de premio debe ser "garantizado" o "pozo".',
            'sponsor_prize.numeric' => 'El aporte del sponsor debe ser un número.',
            'sponsor_prize.min' => 'El aporte del sponsor no puede ser negativo.',
            'platform_rake_percent.numeric' => 'La comisión de la plataforma debe ser un número.',
            'platform_rake_percent.max' => 'La comisión de la plataforma no puede superar 30%.',
            'prize_payouts.*.rank.required_with' => 'Cada posición de premio debe indicar el puesto.',
            'prize_payouts.*.percent.required_with' => 'Cada posición de premio debe indicar el porcentaje.',
            'prize_payouts.*.percent.max' => 'El porcentaje por posición no puede superar 100%.',
            'scheduled_at.date' => 'La fecha de inicio no es válida.',
            'scheduled_at.after' => 'La fecha y hora de inicio debe ser futura.',
        ];
    }

    public function rules() : array
    {
        return [
            'visibility' => ['nullable', 'in:public,private'],
            'ruleset' => ['nullable', 'in:classic,battle'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'category' => ['nullable', 'string', 'max:50'],
            'max_players' => ['required', 'integer', 'min:2', 'max:500'],
            'entry_fee' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'entry_currency_id' => ['nullable', 'string', 'exists:currencies,id'],
            'fee_by_currency' => ['nullable', 'array'],
            'fee_by_currency.*' => ['numeric', 'min:0.01', 'max:999999.99'],
            'prize_type' => ['nullable', 'in:fixed,accumulated'],
            'prize_amount' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'prize_currency_id' => ['nullable', 'string', 'exists:currencies,id'],
            'prize_model' => ['nullable', 'in:guaranteed,pool'],
            'sponsor_prize' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'platform_rake_percent' => ['nullable', 'numeric', 'min:0', 'max:30'],
            'prize_payouts' => ['nullable', 'array'],
            'prize_payouts.*.rank' => ['required_with:prize_payouts', 'integer', 'min:1'],
            'prize_payouts.*.percent' => ['required_with:prize_payouts', 'numeric', 'min:0', 'max:1'],
            'scheduled_at' => ['nullable', 'date', 'after:now'],
            'settings' => ['nullable', 'array'],
            'settings.allow_powerups' => ['nullable', 'boolean'],
            'settings.show_leaderboard' => ['nullable', 'boolean'],
            'settings.pause_disconnect_threshold_percent' => ['nullable', 'integer', 'min:0', 'max:100'],
        ];
    }

    /**
     * Validaciones adicionales que dependen de la combinación de varios campos.
     */
    public function withValidator(ValidatorContract|Validator $validator) : void
    {
        $validator->after(function(Validator $validator) {
            $feeByCurrency = collect($this->input('fee_by_currency', []))
                ->filter(fn ($v) => $v !== null && $v !== '');

            // Cada moneda seleccionada para el cobro de entrada debe existir y estar activa
            if ($feeByCurrency->isNotEmpty()) {
                // PHP convierte las claves numéricas en enteros ("5" => 5) y el id de la moneda llega de BD como
                // texto: la comparación estricta de enteros contra texto rechazaba TODA moneda con id numérico. Se
                // comparan ambos como texto.
                $validIds = \App\Models\Currency::query()
                    ->where('status', 'ACTIVE')
                    ->whereIn('id', $feeByCurrency->keys()->map(fn ($id) => (string) $id)->all())
                    ->pluck('id')
                    ->map(fn ($id) => (string) $id)
                    ->all();

                foreach ($feeByCurrency->keys() as $currencyId) {
                    if (! in_array((string) $currencyId, $validIds, true)) {
                        $validator->errors()->add(
                            'fee_by_currency',
                            'Una de las monedas de entrada seleccionadas no está disponible.',
                        );

                        break;
                    }
                }
            }

            // Si se define un premio fijo con monto, exigir moneda de premio
            $prizeType = $this->input('prize_type', 'accumulated');
            $prizeAmount = (float) $this->input('prize_amount', 0);

            if ($prizeType === 'fixed' && $prizeAmount > 0 && ! $this->filled('prize_currency_id')) {
                $validator->errors()->add(
                    'prize_currency_id',
                    'Selecciona la moneda del premio cuando defines un premio fijo.',
                );
            }

            if ($prizeAmount > 0 && ! $this->filled('prize_currency_id')) {
                $validator->errors()->add(
                    'prize_currency_id',
                    'Selecciona la moneda del premio cuando indicas un monto.',
                );
            }

            // Si se define un aporte de sponsor, exigir moneda de premio
            $sponsorPrize = (float) $this->input('sponsor_prize', 0);
            if ($sponsorPrize > 0 && ! $this->filled('prize_currency_id')) {
                $validator->errors()->add(
                    'prize_currency_id',
                    'Selecciona la moneda del premio cuando defines un aporte de sponsor.',
                );
            }

            // La suma de porcentajes de prize_payouts debe ser ≈ 100% (tolerancia ±1%)
            $prizePayouts = $this->input('prize_payouts');
            if (is_array($prizePayouts) && count($prizePayouts) > 0) {
                $totalPercent = array_sum(array_map(
                    fn ($p) => (float) ($p['percent'] ?? 0),
                    $prizePayouts,
                ));

                if (abs($totalPercent - 1.0) > 0.01) {
                    $validator->errors()->add(
                        'prize_payouts',
                        'La suma de los porcentajes de premio debe ser 100%.',
                    );
                }
            }
        });
    }
}
