<?php

namespace App\Domain\Assistant\Subjects\Room\MootCards;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TopicCards;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Support\Tenancy\CompanyContext;

/**
 * Karty, které smí Bára stáhnout, protože k témuž rozhodnutí ({@see DecisionTopic})
 * se rozhodlo jinak (#1181): čekající karty tématu u subjektu bez karet s termínem. Karta s termínem má vlastní příkaz
 * a stav termínu, ten se vyřídí příkazem, ne stažením. Jediné místo pro konzumenta ({@see WithdrawMootCards}) i
 * nástroj podržení termínu, který vlastní kartou termínu nahrazuje starší otázku téhož tématu.
 */
final readonly class MootCards
{
    public function __construct(private TopicCards $cards, private ProposalTypes $types, private Actions $actions, private TurnSubjects $subjects) {}

    /**
     * Čekající karty tématu `$topic` u subjektu, bez karet s termínem; ve firmě z kontextu.
     *
     * @return list<Proposal>
     */
    public function of(SubjectRef $subject, string $topic): array
    {
        return array_values(array_filter($this->cards->pendingOf($subject, $topic), fn (Proposal $card) => ! $this->hasOwnCommand($card)));
    }

    /**
     * Stáhne čekající karty tématu `$topic`, které založil tento tah (otázka z `ask_tradesman` před podržením): karta
     * termínu je jediná karta k rozhodnutí. Otázky z jiných tahů se nestahují, můžou patřit k jiné zakázce téhož
     * zákazníka a jejich stažení by znamenalo ztrátu požadavku (TODO(#1200): klíč je zatím místnost; stáhne i nástupce, kterého ve stejném tahu založil `replaces` nad otázkou z dřívějšího tahu). Klíč stažení
     * je `$keyPrefix:moot:{id}`.
     */
    public function withdrawOfTurn(AssistantTurn $turn, string $topic, string $keyPrefix): void
    {
        CompanyContext::run($turn->companyId, function () use ($turn, $topic, $keyPrefix): void {
            foreach ($this->of($this->subjects->proposalSubjectOf($turn), $topic) as $card) {
                if ($card->turn_id === $turn->id) {
                    $this->withdraw($turn->companyId, $card, "{$keyPrefix}:moot:{$card->id}");
                }
            }
        });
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
