<?php

namespace App\Domain\Assistant\FollowUp;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Quotes\Discount\Discounts;
use App\Support\Tenancy\CompanyContext;

/**
 * Žádost zákazníka, na kterou řemeslník už odpověděl a zpráva s odpovědí čeká na jeho souhlas (#1819, živé přehrání PR
 * #2361): druhá otázka by se ho ptala na to, co už rozhodl, a hrozila by druhá sleva.
 *
 * Na rozdíl od otázky, která teprve čeká, vyřízená novou věc nepokryje: další tah po ní už nevznikne. Proto platí jen
 * přesná shoda a každá pochybnost vede k nové otázce: totéž téma, tatáž sleva (procento nebo částka) v obou žádostech a tatáž verze
 * téže nabídky. Bez výše slevy („a pátek by šel?“) nebo bez nabídky (sleva na jinou práci) je
 * žádost vždy nová: čeho se týká, kód neodhaduje. Text kód nečte (ADR 0041) a druh první otázky nerozhoduje.
 */
final readonly class AnsweredRequest
{
    /**
     * Fakt pro model, ne pokyn: zpráva odejít nemusí, řemeslník ji může odmítnout, takže z ní nejde nic slíbit. Znění
     * z review PR #2361, čeká na schválení zakladatele. TODO(#746): bez evalu.
     */
    public const string FACT = 'Řemeslník už odpověděl. Zpráva s jeho odpovědí zákazníkovi ještě neodešla: jestli a kdy odejde, rozhodne řemeslník.';

    public function __construct(private AnswerRelay $relay, private RelayedAnswers $answers) {}

    /**
     * Zodpovězená otázka na tutéž žádost, jakou nese `$request` (obsah nové otázky); `null` = nová věc. Kartu `$withdrawn`
     * nová odpověď stahuje, takže na ni nikdo nečeká.
     *
     * @param  array<string, mixed>  $request
     */
    public function of(AssistantTurn $turn, array $request, ?string $withdrawn = null): ?Proposal
    {
        if (Discounts::of($request, Discounts::REQUESTED) === null || ! isset($request['quote_revision_id'])) {
            return null;
        }

        return CompanyContext::run($turn->companyId, function () use ($turn, $request, $withdrawn): ?Proposal {
            $waiting = $this->relay->waiting($turn->companyId, $turn->subjectId);
            $same = array_find($waiting, fn (array $waits): bool => $waits['card']->id !== $withdrawn && $this->asksSame($waits['answer'], $request));

            return $same === null ? null : $same['answer'];
        });
    }

    /** @param  array<string, mixed>  $request */
    private function asksSame(Proposal $answer, array $request): bool
    {
        $topic = $this->answers->topic($answer);

        return $topic !== null && $topic === ($request['topic_kind'] ?? null)
            && Discounts::of($answer->payload, Discounts::REQUESTED) == Discounts::of($request, Discounts::REQUESTED)
            && ($answer->payload['quote_revision_id'] ?? null) === $request['quote_revision_id'];
    }
}
