<?php

namespace App\Domain\Proposals\Types\Question\Contents\PhoneContact;

use App\Domain\Actions\PayloadFields;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\Proposals\Commands\PhoneContact\PhoneContactCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\AnsweredBySentence;
use App\Domain\Proposals\Types\Question\OptionsOnly;
use App\Domain\Proposals\Types\Question\QuestionContentModule;

/**
 * Napsal někdo, koho má řemeslník jen v kontaktech telefonu a Bára ho nezná (#238, zakladatel 23. 12. 2026: „Oznámení bez
 * obsahu, rozhodnete Vy (Doporučeno)“): `{"kind": "phone_contact", "phone": …}`, číslo v E.164. Obsah zprávy karta nenese:
 * zpráva čeká zadržená a Bára ji nečetla. `customer` založí zákazníka a zprávu doručí, `private` ji smaže a číslo označí jako
 * soukromé ({@see PhoneContactCommand}); jinou odpověď karta nebere ({@see OptionsOnly}), ať zpráva nezůstane viset. Větu
 * na kartě složí aplikace; tady je znění pro rozhovor, oznámení a odpověď větou.
 */
final readonly class PhoneContactContent extends QuestionContentModule implements AnsweredBySentence, OptionsOnly
{
    public const string NAME = 'phone_contact';

    public const string CUSTOMER = 'customer';

    public const string PRIVATE = 'private';

    /** Znění otázky ({@see self::spokenQuestion()}); stejné skládá aplikace (`proposalTexts.phoneContact`). */
    private const string QUESTION = 'Z čísla %s mi přišla zpráva. Máš ho v kontaktech, ale mezi zákazníky ho neznám. Je to zákazník?';

    /** Slova odpovědi v rozhovoru: řemeslník nesmí vidět kód možnosti. */
    private const array WORDS = [self::CUSTOMER => 'Je to zákazník', self::PRIVATE => 'Je to soukromé'];

    public function __construct(private IdentifierTypes $identifiers) {}

    public function name(): string
    {
        return self::NAME;
    }

    /** @return array{kind: string, phone: string} */
    public static function content(string $phone): array
    {
        return ['kind' => self::NAME, 'phone' => $phone];
    }

    protected function shape(): array
    {
        return PayloadSchema::object(['kind' => PayloadSchema::names($this->name()), 'phone' => PayloadSchema::TEXT]);
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
        PayloadFields::text($payload, 'phone', $code);
    }

    public function options(array $payload): array
    {
        return array_keys(self::WORDS);
    }

    public function command(array $payload, array $answer): ?CommandCall
    {
        $option = $answer['option'] ?? null;
        $phone = $payload['phone'] ?? null;

        return is_string($phone) && is_string($option) && isset(self::WORDS[$option])
            ? new CommandCall(PhoneContactCommand::NAME, ['phone' => $phone, 'customer' => $option === self::CUSTOMER])
            : null;
    }

    /** Kartu zakládá příjem zprávy, řemeslník o ní z rozhovoru neví: přijde mu i na telefon. */
    public function raisedOutsideTurn(): bool
    {
        return true;
    }

    public function spokenQuestion(array $payload): ?string
    {
        $phone = $payload['phone'] ?? null;

        return is_string($phone) ? sprintf(self::QUESTION, $this->identifiers->get('phone')->shown($phone)) : null;
    }

    public function spokenAnswer(array $payload, array $answer): ?string
    {
        $option = $answer['option'] ?? null;

        return is_string($option) ? self::WORDS[$option] ?? null : null;
    }
}
