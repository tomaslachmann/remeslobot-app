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
 * Odpovědi řemeslníka na věci tohoto zákazníka, ze kterých zpráva zákazníkovi čeká na rozhodnutí řemeslníka a tah ji jinak
 * nevidí (#1819, review PR #2361 S2): po slevě ťuknutím doručí odpověď karta „Poslat nabídku?“ v rozhovoru řemeslníka,
 * navazující tah nevznikne a zákazník má od Báry jen „řekne vám to sám“. Bez tohohle faktu by na „tak co ta sleva?“
 * založila nové předání téže žádosti a řemeslník by dostal otázku, na kterou už odpověděl.
 *
 * Výběr je týž, který zastaví jinou zprávu zákazníkovi ({@see AnswerRelay::waiting()}), z něj jen karty z provedení odpovědi
 * (`follows_id`): zprávu, kterou dal ke schválení navazující tah, vidí tah jako `waiting_reply`. Tah zákazníka dostane jen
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
        $fromExecution = array_filter($this->relay->waiting($turn->companyId, $turn->subjectId), fn (array $waiting): bool => $waiting['card']->follows_id !== null);

        return array_values(array_map(fn (array $waiting): array => $this->view($waiting['answer']), $fromExecution));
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
