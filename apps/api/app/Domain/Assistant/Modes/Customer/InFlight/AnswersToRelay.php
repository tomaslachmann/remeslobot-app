<?php

namespace App\Domain\Assistant\Modes\Customer\InFlight;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Facts\TradesmanWords;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Proposals\PendingProposals;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\RelayedAnswerType;

/**
 * Odpovědi řemeslníka na karty kvůli tomuto zákazníkovi, které mu ještě žádný tah nepředal (#1993; zakladatel 13. 12. 2026:
 * „Bára spojí sama (Doporučeno)“): každou by jinak předal její vlastní navazující tah zvlášť a zákazník by dostal zprávu
 * za každou kartu. Bára je vidí, takže je smí říct v této zprávě; navazující tah té karty pak v historii uvidí, že už odešly.
 *
 * Výběr je stejný jako u navazujícího tahu ({@see CustomerFollowUp}): karta, kterou předává ({@see RelayedAnswers::toCustomer()}),
 * s příkazem až po jeho úspěšném provedení, bez překážky, a jen dokud její navazující tah neskončil. Karta, kterou předává
 * tento tah sám, tu není: má ji jako vstup. Okno {@see self::MINUTES} minut od začátku tahu: co je starší a pořád
 * nepředané, předat nešlo a řeší to předání řemeslníkovi. Řemeslníkova slova jen jako `said` a otázka, jak je dostane
 * navazující tah; celá jeho zpráva z rozhovoru (může mluvit i o jiných lidech) ne.
 *
 * TODO(#1989): kontrola tvrzení v tomto tahu dostane slova z ostatních karet až se `SubjectTradesmanWords`; do té doby
 * předaná cena nebo termín z cizí karty neprojde a tah skončí zálohou.
 *
 * Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class AnswersToRelay
{
    public const int MINUTES = 60;

    public function __construct(
        private PendingProposals $proposals,
        private RelayedAnswers $relayed,
        private CustomerFollowUp $followUp,
        private TurnFollowUps $followUps,
        private ProposalTypes $types,
    ) {}

    /**
     * @return list<array{id: string, said: string, question?: string, answered: array{date: string, weekday: string, time: string}}>
     */
    public function of(AssistantTurn $turn): array
    {
        $own = $this->followUps->of($turn);
        $cards = Proposal::query()
            ->where('subject_type', RoomSubject::NAME)
            ->whereIn('subject_id', $this->proposals->mergedIds(new SubjectRef(RoomSubject::NAME, $turn->subjectId)))
            ->where('answered_at', '>=', $turn->startedAt->utc()->subMinutes(self::MINUTES)->format('Y-m-d H:i:s.uP'))
            ->when($own !== null, fn ($query) => $query->whereKeyNot($own))
            ->orderBy('answered_at')->orderBy('id')
            ->get();

        return array_values(array_filter(array_map(fn (Proposal $card): ?array => $this->waiting($turn, $card) ? $this->view($card) : null, $cards->all())));
    }

    /** Předá kartu navazující tah, a ještě se to nestalo? */
    private function waiting(AssistantTurn $turn, Proposal $card): bool
    {
        $settledOk = $card->outcome === SettlementOutcome::Answered;

        return $card->answerWords() !== null && $card->outcome !== SettlementOutcome::Failed
            && $this->relayed->toCustomer($card)
            && (! $this->followUp->waitsForCommand($card) || $settledOk)
            && $this->followUp->obstacle($card, AssistantMode::Customer) === null
            && ! $this->followUps->ended($turn->companyId, $card->id);
    }

    /**
     * @return array{id: string, said: string, question?: string, answered: array{date: string, weekday: string, time: string}}|null
     */
    private function view(Proposal $card): ?array
    {
        $said = $card->answerWords();
        $answered = TradesmanWords::answered($card, TurnClock::timezone());
        $type = $this->types->find($card->type);
        $question = $type instanceof RelayedAnswerType ? $type->relayedQuestion($card) : null;

        return $said === null || $answered === null ? null : [
            'id' => $card->id,
            'said' => $said,
            ...($question === null ? [] : ['question' => $question]),
            'answered' => $answered,
        ];
    }
}
