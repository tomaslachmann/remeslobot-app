<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\ActorKind;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\SpokenAnswerType;

/**
 * Kde má karta místo v rozhovoru řemeslníka a jestli její vyřízení spustí tah v rozhovoru (#761, #777, #802, #823).
 * Jedno místo pro zápis do rozhovoru (`ProposalEntries` v modulu Conversation) i pro podnět z vyřízení
 * ({@see Events\ProposalSettled}): jedna karta, jedna reakce (rozhodnutí orchestrátora k review #1177, zapsané
 * v #1158). Čte ve firmě z kontextu volajícího.
 *
 * Tah spustí jen karta s odpovědí řečí ({@see SpokenAnswerType::spokenAnswer()}) v rozhovoru toho, kdo ji vyřídil:
 * u karty z jeho rozhovoru odpověď zapsaná za něj, u neprovedené karty z místnosti, jejíž výsledek jde tomu, kdo ji
 * vyřídil, výsledek od systému bez věty za něj (ADR 0049, #1820). Když kartu z cizího rozhovoru vyřídí kolega (#777),
 * řekne to vlastníkovi jen věta od Báry a tah nevznikne. Výsledek karty z místnosti, na jejíž výsledek čeká tah,
 * který na ni odpověděl, je vstupem tahu i po úspěchu ({@see self::outcomeStartsTurn()}, #1821); tatáž podmínka potlačí
 * podnět Hlídače k výsledku ({@see Events\ProposalSettled}).
 */
final readonly class CardConversation
{
    /**
     * Pole vedle uložené odpovědi: odpověď zapsal tah, který na výsledek karty čeká (`answer_card`, #1821, #1809,
     * ADR 0049 zásada 3). Zapisuje ho `Decisions::answerForUser`, jen když to volající řekne
     * (`AnswerCardBySentence::$awaitedInTurn`); čte {@see self::awaitedInTurn()} a {@see self::reportsToAnsweringTurn()}.
     */
    public const string AWAITED = 'awaited_in_turn';

    public function __construct(
        private TurnOrigins $origins,
        private ProposalSubjects $subjects,
        private ProposalTypes $types,
        private WithdrawnBy $withdrawnBy,
    ) {}

    /** Čí rozhovor je místem návrhu: uživatel soukromého subjektu, jinak rozhovor tahu, který návrh založil. */
    public function owner(Proposal $proposal): ?string
    {
        if ($this->privateSubject($proposal)) {
            return strtolower($proposal->subject_id);
        }

        return $proposal->turn_id === null ? null : $this->origins->conversationOwner($proposal->turn_id);
    }

    /** Kdo dostane výsledek karty bez místa v rozhovoru (#802); karta, kterou nevyřídil člověk, nikdo. */
    public function outcomeRecipient(Proposal $proposal): ?string
    {
        return $proposal->turn_id !== null && $this->origins->outcomeGoesToDecider($proposal->turn_id) ? $this->decider($proposal) : null;
    }

    /** Vyřídil kartu v rozhovoru `$userId` někdo jiný (#777)? U soukromého subjektu nikdo jiný nemohl. */
    public function byColleague(Proposal $proposal, string $userId): bool
    {
        return ! $this->privateSubject($proposal) && $this->decider($proposal) !== $userId;
    }

    /** Vyřídil kartu z něčího rozhovoru kolega (#777)? Jeho slova pak nejsou slova vlastníka rozhovoru. */
    public function answeredByColleague(Proposal $proposal): bool
    {
        $owner = $this->owner($proposal);

        return $owner !== null && $this->byColleague($proposal, $owner);
    }

    /** Kdo kartu vyřídil; stažení `answered_by` nemá, kdo ji zrušil, říká událost. */
    public function decider(Proposal $proposal): ?string
    {
        return $this->deciders([$proposal])[$proposal->id];
    }

    /**
     * Kdo vyřídil karty `$proposals` ({@see self::decider()}), stažení jedním dotazem do logu pro všechny. Odpovídá
     * jen člen firmy; u stažení se počítají aktéři druhů `$withdrawnBy`.
     *
     * @param  list<Proposal>  $proposals
     * @param  list<ActorKind>  $withdrawnBy  kdo se u stažení počítá ({@see WithdrawnBy::PEOPLE}, {@see WithdrawnBy::MEMBERS})
     * @return array<string, string|null> podle ID karty
     */
    public function deciders(array $proposals, array $withdrawnBy = WithdrawnBy::PEOPLE): array
    {
        $withdrawn = array_values(array_map(fn (Proposal $card) => $card->id, array_filter($proposals, fn (Proposal $card) => $card->answered_by === null)));
        $withdrawers = $this->withdrawnBy->people($withdrawn, $withdrawnBy);
        $deciders = [];
        foreach ($proposals as $card) {
            $person = $card->answered_by ?? $withdrawers[$card->id] ?? null;
            $deciders[$card->id] = $person === null ? null : strtolower($person);
        }

        return $deciders;
    }

    /** Spustí vyřízení karty tah v rozhovoru řemeslníka? */
    public function startsTurn(Proposal $proposal): bool
    {
        $userId = $this->owner($proposal) ?? ($proposal->outcome === SettlementOutcome::Failed ? $this->outcomeRecipient($proposal) : null);
        $type = $this->types->find($proposal->type);

        return $userId !== null
            && ! $this->byColleague($proposal, $userId)
            && $type instanceof SpokenAnswerType
            && $type->spokenAnswer($proposal) !== null;
    }

    /**
     * Dostane řemeslník výsledek karty v rozhovoru jako vstup tahu? Jako {@see self::startsTurn()} a navíc karta, na jejíž
     * výsledek čeká tah ({@see self::awaitedInTurn()}). Jedna podmínka pro zápis do rozhovoru (`ProposalEntries`) i pro
     * potlačení podnětu k výsledku ({@see Events\ProposalSettled}): jedna karta, jedna reakce vůči řemeslníkovi (#1177).
     */
    public function outcomeStartsTurn(Proposal $proposal): bool
    {
        return $this->startsTurn($proposal) || $this->awaitedInTurn($proposal);
    }

    /**
     * Čeká na výsledek karty z místnosti tah, který na ni odpověděl ({@see self::AWAITED}, odpověď z nástroje
     * `answer_card`, #1821)? Výsledek si vezme on, nebo spustí další tah (ADR 0049 zásady 3 a 4), i po úspěchu;
     * po ťuknutí ani po zavření předání větou (#616) se nečeká a úspěch zůstává bez tahu (#802). Platí už před vyřízením.
     * TODO(#1828): karty z jeho rozhovoru dál dostávají větu zapsanou za něj, ne výsledek od systému.
     */
    public function awaitedInTurn(Proposal $proposal): bool
    {
        return $this->owner($proposal) === null && ($proposal->answer[self::AWAITED] ?? null) === true && $this->outcomeRecipient($proposal) !== null;
    }

    /**
     * Dostane tah, který na kartu odpověděl větou ({@see self::AWAITED}), její výsledek do rozhovoru řemeslníka jako vstup
     * (#1809, ADR 0049 zásady 3 a 4)? Karta z místnosti podle {@see self::awaitedInTurn()}; karta z jeho rozhovoru, kterou
     * nevyřídil kolega, dostane po vyřízení vstup jako po ťuknutí ({@see self::startsTurn()}). Platí už před vyřízením:
     * větou dnes jdou ve vlastním rozhovoru jen schválení a otázka s možnostmi, které větu za něj zapíšou vždy.
     * TODO(#1809): část 2 (další obsahy otázek) musí ověřit, že obsah ve vlastním rozhovoru větu za něj zapíše; jinak by
     * tah po stropu dostal `PENDING` („výsledek dostaneš jako nový vstup“) a nic by nepřišlo.
     * TODO(#1828): u karty z jeho rozhovoru je tím vstupem zatím věta zapsaná za něj, ne výsledek od systému.
     */
    public function reportsToAnsweringTurn(Proposal $proposal): bool
    {
        if (($proposal->answer[self::AWAITED] ?? null) !== true) {
            return false;
        }
        $owner = $this->owner($proposal);

        return $owner === null ? $this->awaitedInTurn($proposal) : ! $this->byColleague($proposal, $owner);
    }

    private function privateSubject(Proposal $proposal): bool
    {
        return $this->subjects->find($proposal->subject_type)?->ownedBySubjectUser() === true;
    }
}
