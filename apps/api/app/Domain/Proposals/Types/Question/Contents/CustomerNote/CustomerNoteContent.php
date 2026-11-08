<?php

namespace App\Domain\Proposals\Types\Question\Contents\CustomerNote;

use App\Domain\Actions\PayloadFields;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\QuestionContentModule;

/**
 * Poznámka od zákazníka (`note_from_customer`, rozhodnutí manažera G3 k #345, návrh §4.1):
 * `{"kind": "customer_note", "text": …}`. Text jsou slova zákazníka; původ „od zákazníka“ nese
 * druh obsahu. Řemeslník rozhodne „Zapamatovat“ (`remember`), nebo „Zahodit“ (`discard`); větu
 * a popisky tlačítek složí aplikace. Zákazník tak parťákovi nic do paměti nenasadí.
 *
 * Předání nenahrazuje (výchozí `false`, #345 Q2): poznámka nenese, co zákazník chce a proč to
 * parťák nedokončil.
 */
final readonly class CustomerNoteContent extends QuestionContentModule
{
    public const string NAME = 'customer_note';

    private const string REMEMBER = 'remember';

    private const string DISCARD = 'discard';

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
        return PayloadSchema::object(['kind' => PayloadSchema::names($this->name()), 'text' => PayloadSchema::TEXT]);
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
        PayloadFields::text($payload, 'text', $code);
    }

    public function options(array $payload): array
    {
        return [self::REMEMBER, self::DISCARD];
    }

    /**
     * „Zahodit“ ani odpověď vlastními slovy kód neprovede.
     *
     * TODO(#284): „Zapamatovat“ má zapsat paměť s původem „od zákazníka“ k subjektu otázky
     * (příkaz zápisu paměti). Do #284 se odpověď jen uloží u otázky; odpovědi „Zapamatovat“
     * z doby před #284 musí #284 vyřídit (G3).
     */
    public function command(array $payload, array $answer): null
    {
        return null;
    }
}
