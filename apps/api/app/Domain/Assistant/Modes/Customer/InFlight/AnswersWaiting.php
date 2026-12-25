<?php

namespace App\Domain\Assistant\Modes\Customer\InFlight;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Facts\TradesmanWords;
use App\Domain\Assistant\FollowUp\AnswerRelay;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RelayedAnswers;

/**
 * Odpovědi řemeslníka na věci tohoto zákazníka, ze kterých zpráva zákazníkovi čeká na rozhodnutí řemeslníka (#1819, review
 * PR #2361 S2). Bez tohohle faktu by Bára na „tak co ta sleva?“ řekla, že odpověď nemá. Platí stejně, ať zprávu nese karta
 * z provedení odpovědi (po slevě ťuknutím „Poslat nabídku?“), nebo ji ke schválení dal navazující tah: tu tah vidí i jako
 * `waiting_reply`, z ní ale nepozná, že řemeslník už odpověděl a na co (živé přehrání K4d: čistě 0 ze 3, po ťuknutí 2 ze 3).
 *
 * Výběr je týž, který zastaví jinou zprávu zákazníkovi ({@see AnswerRelay::waiting()}). Tah zákazníka dostane jen
 * fakt, že odpověď je a čeká: které věci se týká (id, téma rozhodnutí `topic_kind`, u otázky `ask_tradesman` její znění;
 * obojí zvolil tah zákazníka sám) a kdy řemeslník odpověděl. Co odpověděl, ani znění čekající zprávy ne: psal je řemeslníkovi
 * kód z údajů firmy a jestli je zákazník dostane, rozhodne řemeslník.
 *
 * Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class AnswersWaiting
{
    /**
     * Fakt pro model, ne pokyn: zpráva odejít nemusí, řemeslník ji může odmítnout, takže z ní nejde nic slíbit. Znění
     * z review PR #2361, čeká na schválení zakladatele. TODO(#746): bez evalu.
     */
    public const string STATUS = 'Řemeslník už odpověděl. Zpráva s jeho odpovědí zákazníkovi ještě neodešla: jestli a kdy odejde, rozhodne řemeslník.';

    public function __construct(private AnswerRelay $relay, private CustomerFollowUp $followUp, private RelayedAnswers $answers) {}

    /**
     * @return list<array{id: string, topic_kind?: string, question?: string, answered?: array{date: string, weekday: string, time: string}, status: string}>
     */
    public function of(AssistantTurn $turn): array
    {
        return array_map(fn (array $waiting): array => $this->view($waiting['answer']), $this->relay->waiting($turn->companyId, $turn->subjectId));
    }

    /**
     * @return array{id: string, topic_kind?: string, question?: string, answered?: array{date: string, weekday: string, time: string}, status: string}
     */
    private function view(Proposal $answer): array
    {
        $topic = $this->answers->topic($answer);
        $question = $this->followUp->question($answer);
        $answered = TradesmanWords::answered($answer, TurnClock::timezone());

        return [
            'id' => $answer->id,
            ...($topic === null ? [] : ['topic_kind' => $topic]),
            ...($question === null ? [] : ['question' => $question]),
            ...($answered === null ? [] : ['answered' => $answered]),
            'status' => self::STATUS,
        ];
    }
}
