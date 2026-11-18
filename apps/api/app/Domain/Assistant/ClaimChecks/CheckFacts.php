<?php

namespace App\Domain\Assistant\ClaimChecks;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Tools\ReachDetails;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Tenancy\CompanyContext;

/**
 * Podklady kontroly ({@see ClaimCheck}): co ví kód a model neposílá. Otázky řemeslníkovi, které tah
 * doopravdy položil nebo na které odkázal (rozhodnutí manažera k #626), co se v tahu stalo u řemeslníka
 * (#745, s fakty, které k události říká její nástroj, {@see ReachDetails}, #1179) a podklady ze zdroje tahu, třeba slova řemeslníka v navazujícím tahu (#731). Není to druh
 * tvrzení: kontrola je nehodnotí, jen se o ně odpověď opírá, a tvrzení s `rests_on` platí jen v tahu,
 * který ten podklad doopravdy dostal. Za koho parťák mluví (#1061), aby kontrola poznala, že „pan Hájek“
 * je řemeslník. Zvlášť dává zprávy zákazníka z rozhovoru ({@see customerSaid()}, #1208).
 */
final readonly class CheckFacts
{
    /** Kolik posledních zpráv místnosti se prohledá, stejně jako historie zákaznického tahu. */
    private const int HISTORY_LIMIT = 20;

    public function __construct(private TurnJournal $journal, private TurnQuestion $questions, private TurnSources $sources, private CustomerPersonas $personas, private TurnTools $tools, private RoomTimeline $timeline) {}

    /**
     * @return list<array{kind: string, content: array<string, mixed>}>
     */
    public function of(AssistantTurn $turn): array
    {
        $questions = array_map(fn (array $content) => ['kind' => ClaimCheck::TRADESMAN_QUESTION, 'content' => $content], $this->questions->askedContents($turn));
        $reached = array_map(fn (string $event) => ['kind' => ClaimCheck::REACHED_TRADESMAN, 'content' => ['event' => $event, ...$this->details($event)]], $this->journal->steps($turn)->reachedTradesman());
        $source = CompanyContext::run($turn->companyId, fn (): array => $this->sources->of($turn)->checkFacts($turn));

        $speaksFor = $this->personas->of($turn->companyId)->principal()->data();

        return [...$questions, ...$reached, ...$source, ...($speaksFor === null ? [] : [['kind' => ClaimCheck::SPEAKS_FOR, 'content' => $speaksFor]])];
    }

    /**
     * Co v rozhovoru napsal zákazník (#1208): jeho zprávy z posledních zpráv místnosti tahu, od nejstarší.
     * Bára smí zopakovat, co zákazník řekl (plocha, místo, jím navržený čas); kód text nečte, jen ho předá.
     * Místnost, která zmizela, zprávy nemá.
     *
     * @return list<string>
     */
    public function customerSaid(AssistantTurn $turn): array
    {
        return CompanyContext::run($turn->companyId, function () use ($turn): array {
            $room = RoomRedirect::find($turn->subjectId);
            $messages = $room === null ? [] : $this->timeline->before($room->id, null, self::HISTORY_LIMIT);
            $customer = array_filter($messages, fn (RoomMessage $message) => $message->author_kind === AuthorKind::Customer);

            return array_values(array_map(fn (RoomMessage $message) => $message->body, $customer));
        });
    }

    /**
     * Fakta k události u řemeslníka od nástroje, který ji zná; událost bez nich má jen jméno.
     *
     * @return array<string, string>
     */
    private function details(string $event): array
    {
        $detailing = array_filter($this->tools->all(), fn (TurnTool $tool) => $tool instanceof ReachDetails);

        return array_merge([], ...array_values(array_map(fn (ReachDetails $tool) => $tool->reachDetails($event), $detailing)));
    }
}
