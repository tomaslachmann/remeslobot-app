<?php

namespace App\Domain\Assistant\FollowUp;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Žádost zákazníka, na kterou řemeslník už odpověděl a zpráva s odpovědí čeká na jeho souhlas (#1819, živé přehrání PR
 * #2361): druhá otázka by se ho ptala na to, co už rozhodl, a hrozila by druhá sleva.
 *
 * Na rozdíl od otázky, která teprve čeká, vyřízená novou věc nepokryje: další tah po ní už nevznikne. Proto platí jen
 * přesná shoda a každá pochybnost vede k nové otázce: totéž téma, totéž procento slevy v obou žádostech a tatáž verze téže
 * nabídky. Bez procenta („a pátek by šel?“, sleva v korunách) je žádost vždy nová. Text kód nečte (ADR 0041) a druh první
 * otázky nerozhoduje.
 */
final readonly class AnsweredRequest
{
    /**
     * Fakt pro model, ne pokyn: zpráva odejít nemusí, řemeslník ji může odmítnout, takže z ní nejde nic slíbit. Znění
     * z review PR #2361, čeká na schválení zakladatele. TODO(#746): bez evalu.
     */
    public const string FACT = 'Řemeslník už odpověděl. Zpráva s jeho odpovědí zákazníkovi ještě neodešla: jestli a kdy odejde, rozhodne řemeslník.';

    public function __construct(private AnswerRelay $relay, private RelayedAnswers $answers, private JobLookup $jobs) {}

    /**
     * Zodpovězená otázka na tutéž žádost, jakou nese `$request` (obsah nové otázky); `null` = nová věc. Kartu `$withdrawn`
     * nová odpověď stahuje, takže na ni nikdo nečeká.
     *
     * @param  array<string, mixed>  $request
     */
    public function of(AssistantTurn $turn, array $request, ?string $withdrawn = null): ?Proposal
    {
        if (! isset($request['requested_discount_bp'])) {
            return null;
        }

        return CompanyContext::run($turn->companyId, function () use ($turn, $request, $withdrawn): ?Proposal {
            $waiting = $this->relay->waiting($turn->companyId, $turn->subjectId);
            $same = array_find($waiting, fn (array $waits): bool => $waits['card']->id !== $withdrawn
                && $this->asksSame($waits['answer'], $request) && $this->sameQuote($waits['answer'], $request, $turn->subjectId));

            return $same === null ? null : $same['answer'];
        });
    }

    /** @param  array<string, mixed>  $request */
    private function asksSame(Proposal $answer, array $request): bool
    {
        $topic = $this->answers->topic($answer);

        return $topic !== null && $topic === ($request['topic_kind'] ?? null)
            && ($answer->payload['requested_discount_bp'] ?? null) === $request['requested_discount_bp'];
    }

    /**
     * Týká se obojí téže verze téže nabídky? Když ji některá žádost nenese (otázka z `ask_tradesman` nikdy), jen u zákazníka,
     * kterému neodešla víc než jedna nabídka a její poslední verze odešla před odpovědí: jinou myslet nemohl.
     *
     * @param  array<string, mixed>  $request
     */
    private function sameQuote(Proposal $answer, array $request, string $roomId): bool
    {
        if (isset($answer->payload['quote_revision_id'], $request['quote_revision_id'])) {
            return $answer->payload['quote_revision_id'] === $request['quote_revision_id'];
        }
        $jobIds = array_map(fn (Job $job): string => $job->id, $this->jobs->inRoom(RoomCustomer::of($roomId), []));
        /** @var list<string> $quoteIds */
        $quoteIds = $jobIds === [] ? [] : Quote::query()->whereIn('job_id', $jobIds)->pluck('id')->all();
        $sent = array_values(SentQuotes::latestOf($quoteIds));

        return $sent === [] || (count($sent) === 1 && $answer->answered_at !== null && $sent[0]->sent_at?->lessThan($answer->answered_at) === true);
    }
}
