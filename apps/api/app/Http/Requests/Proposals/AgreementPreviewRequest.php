<?php

namespace App\Http\Requests\Proposals;

use App\Domain\Rules\Preview\CrossingDecision;
use Illuminate\Foundation\Http\FormRequest;

/** Co řemeslník na kartě dohod zatím vybral a jak odpověděl na střety. */
final class AgreementPreviewRequest extends FormRequest
{
    /** Dvojice dohod ve střetu (`between` z karty) spojené dvojtečkou, oddělené čárkou. */
    private const string PAIRS = 'regex:/^[0-9a-f-]+:[0-9a-f-]+(,[0-9a-f-]+:[0-9a-f-]+)*$/';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /**
             * Pořadí vybraných dohod oddělené čárkou, prázdné = žádná; bez pole všechny.
             *
             * @example 0,2
             */
            'parts' => ['nullable', 'string', 'max:50', 'regex:/^\d(,\d)*$/'],
            /**
             * Střety s odpovědí „Jednej sama“: `between` z karty, dvojice spojená dvojtečkou, víc jich oddělených čárkou.
             *
             * @example 0:1,1:2
             */
            'act' => ['string', 'max:4000', self::PAIRS],
            /**
             * Střety s odpovědí „Ptej se dál“, stejný tvar jako `act`.
             *
             * @example 0:2
             */
            'ask' => ['string', 'max:4000', self::PAIRS],
        ];
    }

    /** @return list<int>|null */
    public function chosen(): ?array
    {
        return $this->has('parts') ? array_map(intval(...), self::listed($this->string('parts')->value())) : null;
    }

    /** @return list<CrossingDecision> */
    public function decisions(): array
    {
        $said = fn (string $field, bool $acts): array => array_map(function (string $pair) use ($acts): CrossingDecision {
            [$one, $other] = explode(':', $pair);

            return new CrossingDecision([$one, $other], $acts);
        }, self::listed($this->string($field)->value()));

        return [...$said('act', true), ...$said('ask', false)];
    }

    /** @return list<string> */
    private static function listed(string $value): array
    {
        return $value === '' ? [] : explode(',', $value);
    }
}
