<?php

namespace App\Domain\Assistant\Subjects;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Proposals\CustomerPaymentQuestions;
use App\Domain\Proposals\PendingProposals;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Proposals\Types\Question\QuestionContent;
use App\Domain\Proposals\Types\Question\QuestionContents;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Support\Tenancy\CompanyContext;
use Closure;

/**
 * Čekající karta k rozhodnutí (#1181, návrh #1196): jediné místo, kde se hledá, jestli k tématu rozhodnutí
 * ({@see DecisionTopic}) u subjektu tahu už karta čeká. Používá ho otázka z nástroje (`OneCardPerTopic`)
 * i předání z tvrzení `handoff` (`TurnHandoff::waiting()`), ať je jedno rozhodnutí jedna karta, ať kartu
 * založil kdokoli. Počítají se i karty ze spojených míst ({@see PendingProposals::ofMerged()}) a otázka na platbu
 * z místnosti zákazníka ({@see self::ofCustomer()}).
 *
 * Nahrazená karta čeká dál v podobě svého nástupce (#221): téma nástupce, který vlastní nemá (otázka
 * z `replaces` bez `topic_kind`, nástupce předání, TODO(#712)), je téma nejbližšího předchůdce v řetězu
 * nahrazení. Karta z volání s klíčem `$ownKey`, i nahrazená, se nepočítá: to je obnova téhož volání, ne
 * druhá karta (`ToolOutcome`: obnovený tah volání provede znovu ze stejných dat).
 */
final readonly class TopicCards
{
    public function __construct(
        private TurnSubjects $subjects,
        private PendingProposals $pending,
        private QuestionContents $contents,
        private TurnJournal $journal,
        private CustomerPaymentQuestions $payments,
        private ProposalSubjects $proposalSubjects,
    ) {}

    /**
     * Nejstarší čekající karta subjektu tahu, kterou `$matches` uzná za totéž rozhodnutí, nebo `null`.
     * `$matches` dostane kartu, počátek jejího řetězu nahrazení a téma karty (nebo `null`).
     *
     * @param  Closure(Proposal, Proposal, ?string): bool  $matches
     */
    public function first(AssistantTurn $turn, string $ownKey, Closure $matches): ?Proposal
    {
        $subject = $this->subjects->proposalSubjectOf($turn);

        return CompanyContext::run($turn->companyId, function () use ($subject, $ownKey, $matches): ?Proposal {
            foreach ([...$this->pending->ofMerged($subject, QuestionType::NAME), ...$this->ofCustomer($subject)] as $card) {
                $chain = $this->chain($card);
                $own = array_filter($chain, fn (Proposal $link) => $link->idempotency_key === $ownKey) !== [];
                if (! $own && $matches($card, $chain[array_key_last($chain)], $this->topic($chain))) {
                    return $card;
                }
            }

            return null;
        });
    }

    /**
     * Čekající karty z místnosti zákazníka, které rozhodují i o věcech subjektu `$subject` (zakázky, termínu): otázka na
     * platbu (#1522) visí u místnosti, protože ji vyvolal zákazník, ale zapsaná platba budí myšlení nad zakázkou. Bez ní by
     * se tam Bára zeptala podruhé a odpověď na kartu by druhou otázku nezavřela. Místnost sama je má mezi svými kartami;
     * subjekt bez zákazníka žádné. Nejstarší první, ve firmě z kontextu.
     *
     * @return list<Proposal>
     */
    public function ofCustomer(SubjectRef $subject): array
    {
        $room = array_values($this->proposalSubjects->get($subject->type)->roomIds([$subject->id]))[0] ?? null;

        return $room === null || $room === $subject->id ? [] : array_values($this->payments->waitingIn($room)->orderBy('created_at')->orderBy('id')->get()->all());
    }

    /**
     * Čekající karty subjektu `$subject` (i ze spojených míst) tématu `$topic`, nejstarší první; ve firmě z kontextu.
     * Pro vyřízení jedné karty, které vzalo smysl ostatním kartám téhož tématu (#1181).
     *
     * @return list<Proposal>
     */
    public function pendingOf(SubjectRef $subject, string $topic): array
    {
        return array_values(array_filter(
            $this->pending->ofMerged($subject, QuestionType::NAME),
            fn (Proposal $card) => $this->topicOf($card) === $topic,
        ));
    }

    /** Téma karty, i nahrazené (nejbližší karta řetězu, která ho nese), nebo `null`; ve firmě z kontextu. */
    public function topicOf(Proposal $card): ?string
    {
        return $this->topic($this->chain($card));
    }

    /**
     * Druh otázky k tématu `$topic`, kterou volání tahu zajistilo mimo tah a která ještě nemusí existovat
     * (`ToolOutcome::$cards->pendingQuestion`, {@see QuestionContent::raisedOutsideTurn()}:
     * návrh řešení srážky z myšlení po podržení), nebo `null`. Podle tématu modulu obsahu. Odkaz kroku na existující kartu
     * (odmítnutí pravidlem jedna karta k tématu, `waiting_for`, čekající karta řešení srážky `ALREADY_PROPOSED`) se
     * nepočítá: když ji řemeslník mezitím vyřídil, otázka smí vzniknout, a obnova volání složí výsledek ze stejných dat.
     * Nástroj řešení srážky proto k existující kartě `pendingQuestion` nenese. Okraj: karta řešení srážky, na kterou
     * odkázalo pravidlo jedna karta k tématu a kterou řemeslník vyřídí ještě v běhu tahu, se počítá dál. Jediné místo pro `ask_tradesman` i předání z tvrzení `handoff`.
     */
    public function securedInTurn(AssistantTurn $turn, string $topic): ?string
    {
        foreach ($this->journal->steps($turn)->pendingQuestions() as $kind) {
            $content = $this->contents->find($kind);
            if ($content !== null && $content->raisedOutsideTurn() && $content->decisionTopic([]) === $topic) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * Karta a její předchůdci až k počátku řetězu nahrazení; nenahrazená karta je řetězem sama.
     *
     * @return non-empty-list<Proposal>
     */
    private function chain(Proposal $card): array
    {
        $chain = [$card];
        while (($prior = $chain[array_key_last($chain)]->predecessor()) !== null) {
            $chain[] = $prior;
        }

        return $chain;
    }

    /**
     * Téma nejbližší karty řetězu, která ho nese.
     *
     * @param  list<Proposal>  $chain
     */
    private function topic(array $chain): ?string
    {
        foreach ($chain as $link) {
            $topic = $this->contents->tryOf($link->payload)?->decisionTopic($link->payload);
            if ($topic !== null) {
                return $topic;
            }
        }

        return null;
    }
}
