<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\ActorKind;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Types\Answer;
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
 * řekne to vlastníkovi jen věta od Báry a tah nevznikne. Výsledek karty z místnosti, na kterou odpověděl větou
 * v rozhovoru, je vstupem tahu i po úspěchu ({@see self::outcomeStartsTurn()}, #1821); podnět z vyřízení se tím neřídí.
 */
final readonly class CardConversation
{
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
     * Spustí záznam výsledku karty tah v rozhovoru řemeslníka? Jako {@see self::startsTurn()} a navíc karta z místnosti,
     * na kterou odpověděl větou v rozhovoru (uložená odpověď nese jeho zprávy, {@see Answer::messageOf()}): výsledek si
     * vezme tah, který na něj po odpovědi čekal, jinak spustí další (ADR 0049 zásady 3 a 4, #1821). Po ťuknutí zůstává
     * úspěch bez tahu (#802). Platí už před vyřízením, na výsledku karty z místnosti s odpovědí větou nezávisí.
     */
    public function outcomeStartsTurn(Proposal $proposal): bool
    {
        return $this->startsTurn($proposal)
            || ($this->owner($proposal) === null && Answer::messageOf($proposal->answer ?? []) !== null && $this->outcomeRecipient($proposal) !== null);
    }

    private function privateSubject(Proposal $proposal): bool
    {
        return $this->subjects->find($proposal->subject_type)?->ownedBySubjectUser() === true;
    }
}
