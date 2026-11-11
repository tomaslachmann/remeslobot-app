<?php

namespace App\Domain\Proposals\Types\Question\Contents\CustomerNote;

use App\Domain\Actions\PayloadFields;
use App\Domain\Proposals\Commands\RememberCustomerNote\RememberCustomerNoteCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\QuestionContentModule;

/**
 * Poznámka od zákazníka (`relay_customer_note`, rozhodnutí manažera G3 k #345, návrh §4.1):
 * `{"kind": "customer_note", "text": …}`. Text jsou slova zákazníka; původ „od zákazníka“ nese
 * druh obsahu. Řemeslník rozhodne „Zapamatovat“ (`remember`), nebo „Zahodit“ (`discard`); větu
 * a popisky tlačítek složí aplikace. Zákazník tak parťákovi nic do paměti nenasadí.
 *
 * Předání nenahrazuje (výchozí `false`, #345 Q2): poznámka nenese, co zákazník chce a proč to
 * parťák nedokončil.
 *
 * `about_money` (#989): Bára řekla, že je poznámka o penězích; po „Zapamatovat“ z ní vznikne
 * paměť o penězích, kterou slyší jen vlastník firmy. Pole je nepovinné: poznámka bez něj (položená
 * před #989) se chová jako dřív. Nástroj `relay_customer_note` ho posílá vždy.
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

    protected function shape(): array
    {
        return PayloadSchema::object(['kind' => PayloadSchema::names($this->name()), 'text' => PayloadSchema::TEXT], ['about_money' => ['type' => 'boolean']]);
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
        PayloadFields::text($payload, 'text', $code);
        if (array_key_exists('about_money', $payload)) {
            PayloadFields::flag($payload, 'about_money', $code);
        }
    }

    public function options(array $payload): array
    {
        return [self::REMEMBER, self::DISCARD];
    }

    /**
     * Po „Zapamatovat“ si Bára slova zákazníka zapamatuje ({@see RememberCustomerNoteCommand}),
     * s příznakem peněz, když ho poznámka nese. „Zahodit“ ani odpověď vlastními slovy kód neprovede.
     */
    public function command(array $payload, array $answer): ?CommandCall
    {
        return ($answer['option'] ?? null) === self::REMEMBER
            ? new CommandCall(RememberCustomerNoteCommand::NAME, array_intersect_key($payload, array_flip(['text', 'about_money'])))
            : null;
    }
}
