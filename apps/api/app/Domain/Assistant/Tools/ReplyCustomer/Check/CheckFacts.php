<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Check;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Support\Tenancy\CompanyContext;

/**
 * Podklady kontroly ({@see ClaimCheck}): co ví kód a model neposílá. Otázky řemeslníkovi, které tah
 * doopravdy položil nebo na které odkázal (rozhodnutí manažera k #626), co se v tahu stalo u řemeslníka
 * (#745) a podklady ze zdroje tahu, třeba slova řemeslníka v navazujícím tahu (#731). Není to druh
 * tvrzení: kontrola je nehodnotí, jen se o ně odpověď opírá, a tvrzení s `rests_on` platí jen v tahu,
 * který ten podklad doopravdy dostal.
 */
final readonly class CheckFacts
{
    public function __construct(private TurnJournal $journal, private TurnQuestion $questions, private TurnSources $sources) {}

    /**
     * @return list<array{kind: string, content: array<string, mixed>}>
     */
    public function of(AssistantTurn $turn): array
    {
        $questions = array_map(fn (array $content) => ['kind' => ClaimCheck::TRADESMAN_QUESTION, 'content' => $content], $this->questions->askedContents($turn));
        $reached = array_map(fn (string $event) => ['kind' => ClaimCheck::REACHED_TRADESMAN, 'content' => ['event' => $event]], $this->journal->steps($turn)->reachedTradesman());
        $source = CompanyContext::run($turn->companyId, fn (): array => $this->sources->of($turn)->checkFacts($turn));

        return [...$questions, ...$reached, ...$source];
    }
}
