<?php

namespace App\Domain\Proposals\Types\Question\Contents\Handoff;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\DecisionTopic;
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
 * - `customer_notified`: dostane zákazník šablonu předání, nebo už reakci má (šablonu předání z dřívějška, na kterou
 *   pořád čeká, nebo pozdější odpověď), takže mu ji tah neposlal (#1182);
 * - `topic_kind`, `requested_discount_bp`, `quote_id`: nepovinné, když to Bára předala sama tvrzením
 *   `handoff` (#629): o čem má řemeslník rozhodnout a jakou slevu zákazník chce (setiny procenta).
 *   Téma je i téma rozhodnutí karty ({@see DecisionTopic}, #1181); záloha tahu ho nemá.
 *
 * Tah je v `proposals.turn_id`.
 *
 * TODO(#64): volby s částkami složí až #64; téma a slevu ukáže karta v aplikaci s #712.
 */
final readonly class HandoffContent extends QuestionContentModule
{
    public const string NAME = 'handoff';

    /** O čem má řemeslník rozhodnout (návrh §2.2): sdílený výčet témat rozhodnutí (#1181). */
    public const array TOPICS = DecisionTopic::TOPICS;

    private const int MAX_DISCOUNT_BP = 10000;

    public function name(): string
    {
        return self::NAME;
    }

    protected function shape(): array
    {
        return PayloadSchema::object([
            'kind' => PayloadSchema::names($this->name()),
            'reason' => PayloadSchema::TEXT,
            'after_input_id' => PayloadSchema::NULLABLE_ID,
            'last_input_id' => PayloadSchema::ID,
            'pending_tools' => PayloadSchema::listOf(self::tool()),
            'customer_notified' => ['type' => 'boolean'],
        ], [
            'topic_kind' => PayloadSchema::names(...self::TOPICS),
            'requested_discount_bp' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => self::MAX_DISCOUNT_BP],
            'quote_id' => PayloadSchema::NULLABLE_ID,
        ]);
    }

    /** Sleva, kterou zákazník chce: `null` (částku neřekl), nebo 0,01 % až 100 % v setinách procenta. */
    public static function validDiscount(mixed $discount): bool
    {
        return $discount === null || (is_int($discount) && $discount >= 1 && $discount <= self::MAX_DISCOUNT_BP);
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
        $this->validateTopic($payload, $code);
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

    /**
     * Pole tématu, když je předání nese.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws Rejection
     */
    private function validateTopic(array $payload, string $code): void
    {
        if (array_key_exists('topic_kind', $payload)) {
            PayloadFields::oneOf($payload, 'topic_kind', self::TOPICS, $code);
        }
        if (array_key_exists('quote_id', $payload)) {
            PayloadFields::id($payload, 'quote_id', $code, nullable: true);
        }
        if (! self::validDiscount($payload['requested_discount_bp'] ?? null)) {
            throw new Rejection($code, 'Sleva je celé číslo v setinách procenta od 1 do 10000, nebo null.');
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
     * Předání, které Bára dala sama tvrzením `handoff` (nese `topic_kind`, #629), nahradí upřesnění
     * zákazníka jako textová otázka: řemeslník uvidí upřesněné znění místo starého, stejně jako
     * u `ask_tradesman` (zakladatel 16. 11. 2026, #221: „Ano, jako textová otázka (Recommended)“).
     * Záloha tahu téma nemá a nese čekající nástroje, co se mělo stát; ta stojí dál vedle nové otázky.
     *
     * TODO(#712): nástupce je textová otázka, takže karta po nahrazení neukáže téma, slevu
     * (`requested_discount_bp`) ani rozsah zpráv jako pole, jen ve větě Báry.
     */
    public function supersedable(array $payload): bool
    {
        return array_key_exists('topic_kind', $payload);
    }

    /** Bára pozná odpověď v rozhovoru a předání sama zavře (zakladatel 7. 11. 2026, #616). */
    public function closesInConversation(): bool
    {
        return true;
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
