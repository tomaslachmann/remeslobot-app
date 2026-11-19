<?php

namespace App\Domain\Assistant\Subjects\Room\MootCards;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Subjects\TopicCards;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\Question\DecisionTopic;

/**
 * Karty, které smí Bára stáhnout, protože k témuž rozhodnutí ({@see DecisionTopic})
 * se rozhodlo jinak (#1181): čekající karty tématu u subjektu bez karet s termínem. Karta s termínem má vlastní příkaz
 * a stav termínu, ten se vyřídí příkazem, ne stažením. Jediné místo pro konzumenta ({@see WithdrawMootCards}) i
 * nástroj podržení termínu, který vlastní kartou termínu nahrazuje starší otázku téhož tématu.
 */
final readonly class MootCards
{
    public function __construct(private TopicCards $cards, private ProposalTypes $types, private Actions $actions) {}

    /**
     * Čekající karty tématu `$topic` u subjektu, bez karet s termínem; ve firmě z kontextu.
     *
     * @return list<Proposal>
     */
    public function of(SubjectRef $subject, string $topic): array
    {
        return array_values(array_filter($this->cards->pendingOf($subject, $topic), fn (Proposal $card) => ! $this->hasOwnCommand($card)));
    }

    /** Stáhne kartu za parťáka; klíč určuje volající, opakování nic nezdvojí. */
    public function withdraw(string $companyId, Proposal $card, string $key): void
    {
        $this->actions->run(Actor::assistant($companyId), new WithdrawProposal($card->id), $key);
    }

    /** Odkazuje karta na termín (má vlastní příkaz)? Poškozený obsah se bere jako ano: nestahuje se. */
    private function hasOwnCommand(Proposal $card): bool
    {
        try {
            return ($this->types->find($card->type)?->appointmentIds($card) ?? []) !== [];
        } catch (Rejection) {
            return true;
        }
    }
}
