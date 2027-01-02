<?php

namespace App\Domain\Proposals\Commands\AgreeRule;

use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\AgreeRules\AgreementsOnCard;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ProposesAgreements;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Commands\SignsByContent;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Outbound\Stops\StoppedQueue;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Actions\AgreeSignedRule;
use App\Domain\Rules\Preview\AgreementPreview;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RuleOrigin;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Řemeslník potvrdil dohodu, kterou mu Bára navrhla z jeho věty (`propose_rule`, #261): po „ano“
 * se zapíše {@see AgreeRule} za řemeslníka, který souhlasil, s původem `sentence` a odkazem na
 * návrh. Dohoda tak vznikne jen od řemeslníka; parťák ji sám nezapíše nikdy (třída rizika „vždy
 * na potvrzení“). Nabídka z pozorování (karta `learning`, #1214) posílá původ `proposal`; jiný původ
 * než tyhle dva příkaz nezapíše.
 *
 * Nabídka doložená schválenými návrhy (`evidence`, #264: adresy karet, které řemeslník schválil za sebou) je táž karta
 * dohody s původem `proposal`; důkaz ověřil navrhovatel, karta ho řekne počtem a nese jeho adresy.
 *
 * Vynucený druh z věty nese parametry (`params`, #260 b3); druh je ověří a kanonickou větu z nich složí.
 *
 * Text karty skládá ze vstupu ({@see ComposesText}): kanonická věta, pro koho dohoda platí (jméno
 * z databáze) a u nahrazení (`supersedes`) i věta dohody, kterou nahrazuje. Karta tak nemůže říkat
 * jinou dohodu nebo jiného člověka, než jaké se zapíšou. Vstup, který by zápis odmítl (neznámý druh,
 * rozsah, na kterém druh platit nemůže, cizí člověk, nahrazení jiného rozsahu), návrh nezaloží.
 * Dohoda je firmy, ne subjektu návrhu, proto subjekt neřeší.
 *
 * Dohoda, která se kříží s jinou platnou, se na kartě zeptá, co v místě střetu platí ({@see ProposesAgreements}, #2470).
 * Po „jednej sama“ platí v tom jednom střetu ta z obou, která povoluje; po „ptej se dál“ se Bára ptá.
 *
 * Povolení peněz chce podpis zařízení ({@see AgreeRule::needsSignature()}, #1617; zakladatel 5. 11. 2026: „Obličej při
 * potvrzení a povolení (Recommended)“): podepsaný souhlas zapíše {@see AgreeSignedRule}, nepodepsaný odmítne už odpověď
 * na kartu a podruhé zápis dohody.
 */
final readonly class AgreeRuleCommand implements ProposesAgreements, ReportsOutcome, SignsByContent
{
    public const string NAME = 'agree_rule';

    /** Kód odmítnutí, když člověk nebo zakázka rozsahu ve firmě není: navrhovatel podle něj poradí, jak ID najít. */
    public const string SCOPE_NOT_FOUND = 'rule_scope_not_found';

    /** Karta: věta dohody, co nahradí a ukončí ({@see self::CARD_REPLACES}, {@see self::CARD_ENDS}) a pro koho platí. */
    private const string CARD = 'Mám se tím řídit? „%s“%s Platí pro: %s.';

    /** Karta nabídky doložené schváleními (#264): `%d` je počet návrhů schválených za sebou, zbytek jako {@see self::CARD}. */
    private const string CARD_PROVEN = 'Posledních %d takových návrhů jsi schválil beze změny. Mám je dělat sama? „%s“%s Platí pro: %s.';

    /** Kterou dohodu nová nahradí. */
    private const string CARD_REPLACES = ' Nahradí dohodu „%s“';

    /** Kterou odporující dohodu zápis ukončí (#260 b3, review #1431 kolo 2 S1). */
    private const string CARD_ENDS = ' Ukončí dohodu „%s“';

    public function __construct(private AgreementsOnCard $agreements) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function text(array $input): ?string
    {
        try {
            $preview = $this->preview($input);
        } catch (Rejection|ModelNotFoundException) {
            return null;
        }
        [$agreement] = $preview->agreements;
        $changes = ($agreement->replaced === null ? '' : sprintf(self::CARD_REPLACES, $agreement->replaced->sentence))
            .implode('', array_map(fn (RuleInEffect $ended) => sprintf(self::CARD_ENDS, $ended->sentence), $agreement->ended));
        $proven = count(is_array($input['evidence'] ?? null) ? $input['evidence'] : []);
        $card = $proven === 0
            ? sprintf(self::CARD, $agreement->sentence, $changes, $agreement->for)
            : sprintf(self::CARD_PROVEN, $proven, $agreement->sentence, $changes, $agreement->for);

        return implode(' ', array_filter([$card, ...$preview->notes, $agreement->caveat]));
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        AgreementInput::check($input, ['origin', 'evidence']);
        // Důkaz nese jen nabídka z pozorování: karta z věty řemeslníka se o schválené návrhy neopírá (#264).
        if (array_key_exists('evidence', $input)) {
            PayloadFields::texts($input, 'evidence', 'invalid_payload');
        }
        if (array_key_exists('origin', $input) || array_key_exists('evidence', $input)) {
            PayloadFields::oneOf($input, 'origin', [RuleOrigin::Proposal->value], 'invalid_payload');
        }
        $this->agreements->proposed([$input]);
    }

    public function preview(array $input, ?array $chosen = null, array $decisions = []): AgreementPreview
    {
        return $this->agreements->preview([$input], $chosen, $decisions);
    }

    /** Bez znalosti obsahu podpis nechce; podle obsahu rozhoduje {@see self::requiresSignatureFor()}. */
    public function requiresSignature(): bool
    {
        return false;
    }

    public function requiresSignatureFor(array $input): bool
    {
        return $this->agreements->requiresSignature([$input]);
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return $this->agreements->agree($actor, $command, [$command->input]);
    }

    /**
     * Zprávy čekající na odeslání, které nová dohoda („nikdy nezahajuj“) zastaví (#2064, živá zkouška 34): ať Bára ví,
     * že schválená ranní zpráva neodejde, a neřekne opak.
     */
    public function outcomeNote(Result $result): ?string
    {
        return app(StoppedQueue::class)->note();
    }
}
