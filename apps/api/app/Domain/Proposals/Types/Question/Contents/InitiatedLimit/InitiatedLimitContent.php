<?php

namespace App\Domain\Proposals\Types\Question\Contents\InitiatedLimit;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\QuestionContentModule;
use App\Support\Time\LocalDate;
use InvalidArgumentException;

/**
 * Otázka po stropu zahajovaných zpráv (#36, rozhodnutí zakladatele 3. 11. 2026, bod 3:
 * „Odmítnout + zeptat se“): `{"kind": "initiated_limit", "local_date": …, "limit": 3}`.
 * Parťák zákazníkovi místnosti (subjekt návrhu) ten den sám napsal už `limit` zpráv a další
 * neposlal. Jen odkazy a čísla, větu složí aplikace. Řemeslník odpovídá vlastními slovy;
 * jeho pokyn („napiš mu“) je pak zpráva na pokyn řemeslníka a do stropu se nepočítá.
 */
final readonly class InitiatedLimitContent extends QuestionContentModule
{
    public const string NAME = 'initiated_limit';

    public function name(): string
    {
        return self::NAME;
    }

    public function payloadSchema(): string
    {
        return PayloadSchema::json($this->shape());
    }

    /**
     * Tvar obsahu: schéma pro kontrakt i seznam polí pro validaci.
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    private function shape(): array
    {
        return PayloadSchema::object([
            'kind' => PayloadSchema::names($this->name()),
            'local_date' => PayloadSchema::DATE,
            'limit' => PayloadSchema::COUNT,
        ]);
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
        PayloadFields::count($payload, 'limit', $code);

        try {
            LocalDate::fromString(PayloadFields::text($payload, 'local_date', $code));
        } catch (InvalidArgumentException $e) {
            throw new Rejection($code, $e->getMessage());
        }
    }

    public function options(array $payload): array
    {
        return [];
    }

    /** Odpověď vlastními slovy dostane parťák v dalším tahu; kód jí nerozumí. */
    public function command(array $payload, array $answer): null
    {
        return null;
    }
}
