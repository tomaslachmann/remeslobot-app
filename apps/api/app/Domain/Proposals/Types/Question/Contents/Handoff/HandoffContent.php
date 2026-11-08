<?php

namespace App\Domain\Proposals\Types\Question\Contents\Handoff;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\QuestionContentModule;
use App\Support\Registry\Named;

/**
 * Otázka s předáním (CONTEXT: Předání; rozhodnutí zakladatele 2. 11. 2026: řemeslník se
 * dozví, „co přesně se má stát, co kdo chtěl“): `{"kind": "handoff", …}`. Jen odkazy a kód,
 * žádná věta z kódu; text z nich složí aplikace. Řemeslník odpovídá vlastními slovy:
 *
 * - `reason`: kód důvodu (modul zálohy tahu, třeba `retries_exhausted`);
 * - `after_input_id`, `last_input_id`: rozsah vstupů subjektu, kdo co chtěl;
 * - `pending_tools`: volání nástrojů bez výsledku, co se mělo stát;
 * - `customer_notified`: dostane zákazník šablonu předání.
 *
 * Tah je v `proposals.turn_id`.
 */
final readonly class HandoffContent extends QuestionContentModule
{
    public const string NAME = 'handoff';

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
            'reason' => PayloadSchema::TEXT,
            'after_input_id' => PayloadSchema::NULLABLE_ID,
            'last_input_id' => PayloadSchema::ID,
            'pending_tools' => PayloadSchema::listOf(self::tool()),
            'customer_notified' => ['type' => 'boolean'],
        ]);
    }

    /**
     * Čekající volání nástroje v seznamu `pending_tools`.
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    private static function tool(): array
    {
        return PayloadSchema::object(['reply_seq' => PayloadSchema::COUNT, 'tool_index' => PayloadSchema::COUNT, 'tool_name' => PayloadSchema::TEXT]);
    }

    /**
     * @throws Rejection
     */
    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
        $reason = PayloadFields::text($payload, 'reason', $code);
        PayloadFields::id($payload, 'after_input_id', $code, nullable: true);
        PayloadFields::id($payload, 'last_input_id', $code);
        PayloadFields::flag($payload, 'customer_notified', $code);
        $tools = $payload['pending_tools'];

        if (preg_match('/'.Named::PATTERN.'/', $reason) !== 1 || ! is_array($tools) || ! array_is_list($tools)) {
            throw new Rejection($code, 'Kód důvodu je jméno modulu a čekající nástroje seznam.');
        }
        foreach ($tools as $tool) {
            /** @var array<string, mixed> $tool */
            $tool = is_array($tool) ? $tool : [];
            PayloadSchema::only($tool, self::tool(), $code);
            PayloadFields::count($tool, 'reply_seq', $code);
            PayloadFields::count($tool, 'tool_index', $code);
            PayloadFields::text($tool, 'tool_name', $code);
        }
    }

    public function options(array $payload): array
    {
        return [];
    }

    public function command(array $payload, array $answer): null
    {
        return null;
    }

    /**
     * Konec rozsahu vstupů: `last_input_id` je včetně a poslední vstup tahu, takže je to poslední
     * zpráva z rozsahu; `after_input_id` je jen jeho začátek.
     */
    public function customerInputId(array $payload): string
    {
        /** @var string validate() hlídá UUID */
        return $payload['last_input_id'];
    }
}
