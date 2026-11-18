<?php

namespace App\Domain\Assistant\Subjects;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Proposals\PendingProposals;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Proposals\Types\Question\QuestionContents;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Support\Tenancy\CompanyContext;
use Closure;

/**
 * Čekající karta k rozhodnutí (#1181, návrh #1196): jediné místo, kde se hledá, jestli k tématu rozhodnutí
 * ({@see DecisionTopic}) u subjektu tahu už karta čeká. Používá ho otázka z nástroje (`OneCardPerTopic`)
 * i předání z tvrzení `handoff` (`TurnHandoff::waiting()`), ať je jedno rozhodnutí jedna karta, ať kartu
 * založil kdokoli. Počítají se i karty ze spojených míst ({@see PendingProposals::ofMerged()}).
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
            foreach ($this->pending->ofMerged($subject, QuestionType::NAME) as $card) {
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
