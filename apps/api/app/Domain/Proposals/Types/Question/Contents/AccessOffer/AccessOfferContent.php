<?php

namespace App\Domain\Proposals\Types\Question\Contents\AccessOffer;

use App\Domain\AccessGrants\Kinds\AccessKinds;
use App\Domain\AccessGrants\Kinds\GrantsOnCard;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\DeclineAccess\DeclineAccessCommand;
use App\Domain\Proposals\Commands\GrantAccess\GrantAccessCommand;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\AnsweredBySentence;
use App\Domain\Proposals\Types\Question\CardOnlyAnswers;
use App\Domain\Proposals\Types\Question\QuestionContentModule;
use App\Domain\Proposals\Types\Question\QuestionType;
use Illuminate\Support\Facades\Lang;

/**
 * Nabídka přístupu „Povolit / Teď ne“ (#1634, #1635, story #82 UC-3): `{"kind": "access_offer", "access": …, "text": …, "sees": …}`.
 * `text` je věta Báry, co z přístupu řemeslník bude mít; `sees`, co Bára s přístupem uvidí a co ne, dává kód podle druhu
 * (`lang/cs/access_grants.php`, {@see self::content()}), ať si to model nevymyslí (spec #1, příběh 18); jiné znění
 * obsah odmítne.
 *
 * „Teď ne“ zapíše odmítnutí s klidem 14 dní ({@see DeclineAccessCommand}), ťuknutím i větou v rozhovoru
 * ({@see AnsweredBySentence}, zakladatel 6. 12. 2026: karty jdou vyřídit větou; ADR 0049). „Povolit“ zapíše udělení
 * ({@see GrantAccessCommand}) a karta ho nabízí jen u druhu, který telefon z karty umí povolit ({@see GrantsOnCard}).
 * Ťuknutí na „Povolit“ telefon pošle až po tom, co mu oprávnění dal systém, a věta ho nahradit nesmí: Bára by měla přístup,
 * který telefon nedal ({@see CardOnlyAnswers}). Že systém oprávnění opravdu dal, server ověřit nemůže.
 */
final readonly class AccessOfferContent extends QuestionContentModule implements AnsweredBySentence, CardOnlyAnswers
{
    public const string NAME = 'access_offer';

    public const string NOT_NOW = 'not_now';

    public const string ALLOW = 'allow';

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
            throw new Rejection($code, 'To, co s přístupem uvidím, určuje druh přístupu. Návrh to nemůže změnit.');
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

    /**
     * Klíč skupiny nabídky přístupu `$access` v rozhovoru člena `$userId` (#226): táž nabídka u člena čeká nejvýš jednou.
     * Podle něj nabídku zakládá nástroj Báry ({@see OfferAccessTool}) a podle něj ji najde Účet ({@see OpenAccessOffer}).
     */
    public static function groupKey(string $userId, string $access): string
    {
        return RaiseProposal::groupKey(QuestionType::NAME, new SubjectRef(ConversationSubject::NAME, $userId), self::NAME.':'.$access);
    }

    /** „Povolit“ jen u druhu, který telefon z karty umí povolit; „Teď ne“ vždy. */
    public function options(array $payload): array
    {
        return $this->kinds->grantsOnCard(is_string($payload['access'] ?? null) ? $payload['access'] : '') ? [self::ALLOW, self::NOT_NOW] : [self::NOT_NOW];
    }

    public function cardOnlyOptions(array $payload): array
    {
        return [self::ALLOW];
    }

    public function command(array $payload, array $answer): ?CommandCall
    {
        $access = $payload['access'] ?? null;

        return match ($answer['option'] ?? null) {
            self::ALLOW => is_string($access) ? new CommandCall(GrantAccessCommand::NAME, GrantAccessCommand::input($access)) : null,
            self::NOT_NOW => is_string($access) ? new CommandCall(DeclineAccessCommand::NAME, DeclineAccessCommand::input($access)) : null,
            default => null,
        };
    }

    /** Věta Báry a co s přístupem uvidí: znění karty v rozhovoru, v oznámení i pro odpověď větou. */
    public function spokenQuestion(array $payload): ?string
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
