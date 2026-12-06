<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Types\ProposalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\SpokenAnswerType;

/**
 * Kde má karta místo v rozhovoru řemeslníka a jestli její vyřízení spustí tah v rozhovoru (#761, #777, #802, #823).
 * Jedno místo pro zápis do rozhovoru (`ProposalEntries` v modulu Conversation) i pro podnět z vyřízení
 * ({@see Events\ProposalSettled}): jedna karta, jedna reakce (rozhodnutí orchestrátora k review #1177, zapsané
 * v #1158). Čte ve firmě z kontextu volajícího.
 *
 * Tah spustí jen odpověď řečí ({@see SpokenAnswerType::spokenAnswer()}) zapsaná za toho, kdo kartu vyřídil, do
 * rozhovoru, kde karta je: u karty z jeho rozhovoru, a u neprovedené karty, jejíž výsledek jde tomu, kdo ji
 * vyřídil. Když kartu z cizího rozhovoru vyřídí kolega (#777), řekne to vlastníkovi jen věta od Báry a tah
 * nevznikne.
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
     * Spustí tah v rozhovoru řemeslníka vyřízení karty, na kterou už odpověděl, ale exekutor ji ještě nevyřídil (#1812)?
     * Totéž pravidlo jako {@see self::startsTurn()} nad kartou s výsledkem, který jí dá rozhodnutí bez příkazu
     * ({@see ProposalType::settle()}); neprovedený příkaz dá `failed`, ale karta v jeho rozhovoru mluví i tak.
     * Obsah, který dnešní tvar nepřečte, tah nespustí.
     */
    public function answerStartsTurn(Proposal $answered): bool
    {
        if ($answered->outcome !== null) {
            return $this->startsTurn($answered);
        }
        $settled = clone $answered;
        try {
            $settled->outcome = $this->types->find($answered->type)?->settle($answered)->outcome;
        } catch (Rejection) {
            return false;
        }

        return $settled->outcome !== null && $this->startsTurn($settled);
    }

    private function privateSubject(Proposal $proposal): bool
    {
        return $this->subjects->find($proposal->subject_type)?->ownedBySubjectUser() === true;
    }
}
