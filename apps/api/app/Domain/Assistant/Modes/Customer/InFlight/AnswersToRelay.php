<?php

namespace App\Domain\Assistant\Modes\Customer\InFlight;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Facts\SubjectTradesmanWords;
use App\Domain\Assistant\ClaimChecks\Facts\TradesmanWords;
use App\Domain\Assistant\FollowUp\AnswerRelay;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Proposals\Proposal;

/**
 * Odpovědi řemeslníka na karty kvůli tomuto zákazníkovi, které mu ještě žádný tah nepředal (#1993; zakladatel 13. 12. 2026:
 * „Bára spojí sama (Doporučeno)“): každou by jinak předal její vlastní navazující tah zvlášť a zákazník by dostal zprávu
 * za každou kartu. Bára je vidí, takže je smí říct v této zprávě; navazující tah té karty pak v historii uvidí, že už odešly.
 *
 * Výběr je jeden pro tento blok i pro to, co zastaví jinou zprávu zákazníkovi ({@see AnswerRelay::toRelay()}, #1819): odpověď,
 * kterou předá navazující tah (karta, nebo slib při zavření předání v rozhovoru), bez překážky a jen dokud ten tah neskončil,
 * v okně {@see AnswerRelay::MINUTES} minut před začátkem tahu: co je starší a pořád nepředané, předat nešlo a řeší to předání
 * řemeslníkovi. Z něj jen karty, jejichž slova dokládají jako podklad kontroly tvrzení ({@see SubjectTradesmanWords::evidences()},
 * #1989; kontrola je pak v tomto tahu uzná i u cizí karty). Karta, kterou předává tento tah sám, tu není: má ji jako vstup.
 * Řemeslníkova slova jen jako `said` a otázka, jak je dostane navazující tah; celá jeho zpráva z rozhovoru (může mluvit
 * i o jiných lidech) ne.
 *
 * Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class AnswersToRelay
{
    public function __construct(private AnswerRelay $relay, private CustomerFollowUp $followUp, private TurnFollowUps $followUps) {}

    /**
     * @return list<array{id: string, said: string, question?: string, answered: array{date: string, weekday: string, time: string}}>
     */
    public function of(AssistantTurn $turn): array
    {
        $own = $this->followUps->of($turn);
        $cards = array_filter(
            $this->relay->toRelay($turn->companyId, $turn->subjectId, AssistantMode::Customer, $turn->startedAt),
            fn (Proposal $card): bool => $card->id !== $own && SubjectTradesmanWords::evidences($card),
        );

        return array_values(array_filter(array_map($this->view(...), $cards)));
    }

    /**
     * @return array{id: string, said: string, question?: string, answered: array{date: string, weekday: string, time: string}}|null
     */
    private function view(Proposal $card): ?array
    {
        $said = $card->answerWords();
        $answered = TradesmanWords::answered($card, TurnClock::timezone());
        $question = $this->followUp->question($card);

        return $said === null || $answered === null ? null : [
            'id' => $card->id,
            'said' => $said,
            ...($question === null ? [] : ['question' => $question]),
            'answered' => $answered,
        ];
    }
}
