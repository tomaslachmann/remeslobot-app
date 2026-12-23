<?php

namespace App\Domain\Assistant\Tools\CollidingMoves;

use App\Domain\Assistant\Tools\CancelCalendarEntry\CancelCalendarEntryTool;
use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
use App\Domain\Assistant\Tools\RecordAbsence\RecordAbsenceTool;
use App\Domain\Assistant\Tools\RecordBusyTime\RecordBusyTimeTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;
use Closure;

/**
 * Kartu přesunů z {@see CollidingMoves} vyřídí dohoda o termínech stejně jako přesun jednoho termínu (#1611; zakladatel
 * 23. 12. 2026: „Řídí dohoda o termínech (Doporučeno)“): s platnou dohodou Bára zákazníkům napíše sama a řemeslníkovi to
 * řekne podle výsledku karty, bez ní karta čeká na něj. Jestli dohoda platí, rozhoduje {@see CardByAgreement}; tady se jen
 * pozná, kdy se jí zeptat: až po posledním zápisu do kalendáře v téže odpovědi modelu („ve středu a ve čtvrtek mám
 * obsazeno“ jsou dva), jinak by zákazníkovi odešel čas, který další zápis hned zabere.
 */
final readonly class MovesByAgreement
{
    /** Nástroje, které mění zabraný čas a s ním i navržené přesuny. */
    private const array CALENDAR_TOOLS = [RecordAbsenceTool::NAME, RecordBusyTimeTool::NAME, CancelCalendarEntryTool::NAME];

    public function __construct(private CardByAgreement $agreement) {}

    /**
     * Obnovený tah: o kartě už tohle volání nechalo rozhodnout dohodu, znovu se nic nenavrhuje; jinak `null`.
     *
     * @param  (Closure(list<string>): string)|null  $left  věta o termínech bez návrhu podle ID termínů na kartě
     */
    public function resumed(ToolRun $run, ToolOutcome $recorded, ?Closure $left = null): ?ToolOutcome
    {
        $decided = $this->agreement->resumed($run);
        if ($decided === null) {
            return null;
        }
        $card = CompanyContext::run($run->turn->companyId, fn (): ?Proposal => Proposal::query()->find($decided->proposalId));

        return self::told($recorded, $decided, $left === null ? '' : $left(array_keys(WaitingMoves::moves(WaitingMoves::itemsOf($card === null ? [] : [$card])))));
    }

    /** Rozhodne o kartě až další zápis téže odpovědi? */
    public function held(ToolRun $run): bool
    {
        return array_intersect(self::CALENDAR_TOOLS, $run->laterTools) !== [];
    }

    /**
     * Zápis `$recorded` s kartou `$card` vyřízenou dohodou a s termíny bez návrhu `$left`, nebo `null`, když karta čeká
     * dál: dohoda ji nepovolí, nebo o ní rozhodne až další zápis téže odpovědi.
     */
    public function decided(ToolRun $run, ToolOutcome $recorded, string $card, string $left = ''): ?ToolOutcome
    {
        $decided = $this->held($run) ? null : $this->agreement->decided($run, $card, $recorded->actionInvocationId);

        return $decided === null ? null : self::told($recorded, $decided, $left);
    }

    /**
     * Výsledek zápisu, který čekající karty `$waiting` nemění: kartu, kterou v tomhle tahu nechal na později dřívější
     * zápis, teď smí vyřídit dohoda. Karta z dřívějšího tahu čeká dál, na tu se už Bára ptala.
     *
     * @param  list<Proposal>  $waiting
     */
    public function unchanged(ToolRun $run, ToolOutcome $recorded, array $waiting): ToolOutcome
    {
        $card = array_find($waiting, fn (Proposal $card): bool => $card->turn_id === $run->turn->id);

        return ($card === null ? null : $this->decided($run, $recorded, $card->id)) ?? $recorded;
    }

    private static function told(ToolOutcome $recorded, ToolOutcome $decided, string $left = ''): ToolOutcome
    {
        return new ToolOutcome("{$recorded->text} Navržený přesun termínů: {$decided->text}{$left}", actionInvocationId: $recorded->actionInvocationId, proposalId: $decided->proposalId);
    }
}
