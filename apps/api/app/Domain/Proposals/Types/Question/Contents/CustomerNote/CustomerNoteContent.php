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
     * Po „Zapamatovat“ si Bára slova zákazníka zapamatuje ({@see RememberCustomerNoteCommand}).
     * „Zahodit“ ani odpověď vlastními slovy kód neprovede. Poznámku, kterou už řemeslník nechal
     * zapomenout ({@see CustomerNoteTrace}, prázdný text), také ne: opožděné vyřízení odpovědi
     * by jinak chtělo zapsat prázdnou paměť pod klíčem té zapomenuté.
     */
    public function command(array $payload, array $answer): ?CommandCall
    {
        return ($answer['option'] ?? null) === self::REMEMBER && $payload['text'] !== '' ? new CommandCall(RememberCustomerNoteCommand::NAME, ['text' => $payload['text']]) : null;
    }
}
