<?php

namespace App\Domain\Proposals\Types\Question\Contents\AccessOffer;

use App\Domain\AccessGrants\Kinds\AccessKinds;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\DeclineAccess\DeclineAccessCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\AnsweredBySentence;
use App\Domain\Proposals\Types\Question\QuestionContentModule;
use Illuminate\Support\Facades\Lang;

/**
 * Nabídka přístupu „Povolit / Teď ne“ (#1634, story #82 UC-3): `{"kind": "access_offer", "access": …, "text": …, "sees": …}`.
 * `text` je věta Báry, co z přístupu řemeslník bude mít; `sees`, co Bára s přístupem uvidí a co ne, dává kód podle druhu
 * (`lang/cs/access_grants.php`, {@see self::content()}), ať si to model nevymyslí (spec #1, příběh 18); jiné znění
 * obsah odmítne.
 *
 * „Teď ne“ zapíše odmítnutí s klidem 14 dní ({@see DeclineAccessCommand}). „Povolit“ kód neprovede: přístup udělí jen
 * telefon uživatele po oprávnění systému přes `POST …/access-grants/{kind}/grant` (#77, #1635), karta ani Bára ho udělit
 * nemůžou. Proto karta nemá odpověď větou ({@see AnsweredBySentence}): Bára by za
 * řemeslníka „povolila“ bez oprávnění telefonu.
 */
final readonly class AccessOfferContent extends QuestionContentModule
{
    public const string NAME = 'access_offer';

    public const string ALLOW = 'allow';

    public const string NOT_NOW = 'not_now';

    /** Slova odpovědi v rozhovoru: řemeslník nesmí vidět kód možnosti. */
    private const array WORDS = [self::ALLOW => 'Povolit', self::NOT_NOW => 'Teď ne'];

    public function __construct(private AccessKinds $kinds) {}

    public function name(): string
    {
        return self::NAME;
    }

    protected function shape(): array
    {
        return PayloadSchema::object(['kind' => PayloadSchema::names($this->name()), 'access' => PayloadSchema::TEXT, 'text' => PayloadSchema::TEXT, 'sees' => PayloadSchema::TEXT]);
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
        PayloadFields::text($payload, 'text', $code);
        $access = PayloadFields::oneOf($payload, 'access', array_map(fn ($kind) => $kind->name(), $this->kinds->all()), $code);
        if (($payload['sees'] ?? null) !== self::sees($access)) {
            throw new Rejection($code, 'Co Bára s přístupem uvidí, říká druh přístupu, ne návrh.');
        }
    }

    /**
     * Obsah nabídky přístupu `$access` s větou Báry `$text` a tím, co s přístupem uvidí.
     *
     * @return array{kind: string, access: string, text: string, sees: string}
     */
    public static function content(string $access, string $text): array
    {
        return ['kind' => self::NAME, 'access' => $access, 'text' => $text, 'sees' => self::sees($access)];
    }

    public function options(array $payload): array
    {
        return array_keys(self::WORDS);
    }

    public function command(array $payload, array $answer): ?CommandCall
    {
        return ($answer['option'] ?? null) === self::NOT_NOW && is_string($payload['access'] ?? null)
            ? new CommandCall(DeclineAccessCommand::NAME, DeclineAccessCommand::input($payload['access']))
            : null;
    }

    /**
     * Věta Báry a co s přístupem uvidí, pro oznámení, kontrolu a navazující tah. Odpovědí zprávou v rozhovoru není
     * (`spokenQuestion` nemá): karta čeká na ťuknutí, „Povolit“ musí projít oprávněním telefonu.
     */
    public function plainQuestion(array $payload): ?string
    {
        $text = $payload['text'] ?? null;
        $sees = $payload['sees'] ?? null;

        return is_string($text) && is_string($sees) ? trim($text.' '.$sees) : null;
    }

    public function spokenAnswer(array $payload, array $answer): ?string
    {
        $option = $answer['option'] ?? null;

        return is_string($option) && isset(self::WORDS[$option]) ? self::WORDS[$option] : parent::spokenAnswer($payload, $answer);
    }

    /** Co Bára s přístupem `$access` uvidí a co ne; druh bez textu nic. */
    public static function sees(string $access): string
    {
        $key = 'access_grants.kinds.'.$access.'.sees';

        return $access !== '' && Lang::has($key) ? (string) __($key) : '';
    }
}
