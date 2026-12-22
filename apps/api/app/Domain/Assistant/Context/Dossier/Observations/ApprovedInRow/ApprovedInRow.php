<?php

namespace App\Domain\Assistant\Context\Dossier\Observations\ApprovedInRow;

use App\Domain\Assistant\Approvals\ApprovalStreaks;
use App\Domain\Assistant\Context\Dossier\Cards\SettledCards;
use App\Domain\Assistant\Context\Dossier\Observations\ObservationSource;
use App\Domain\Proposals\Proposal;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Postřeh „tolik návrhů v oblasti jsi schválil za sebou beze změny“ (#264): fakt, o který Bára opře nabídku vyšší
 * samostatnosti (`propose_rule`). Řádek je řada, kterou kód jako důkaz uzná ({@see ApprovalStreaks::offerable()}):
 * druh dohody, oblast, koho se karty týkají (rozsah `scope` a `scope_id` s popiskem `for`: celá firma, nebo jeden
 * zákazník), počet, odkazy na karty a čas posledního schválení. Jestli a kdy dohodu nabídne, rozhodne Bára; řádek
 * neříká, co z něj plyne. Okno složky se na řadu nevztahuje (jako u `declined_offers`): pět faktur se za 14 dní
 * sejít nemusí. Jen ve složce firmy (porada), jako `card_results`.
 */
final readonly class ApprovedInRow implements ObservationSource
{
    public const string NAME = 'approved_in_row';

    public function __construct(private ApprovalStreaks $streaks) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $since, Timezone $timezone, int $limit): array
    {
        if (($focus['company_wide'] ?? false) !== true) {
            return [];
        }
        $rows = [];
        foreach ($this->streaks->offerable() as $streak) {
            $rows[] = [
                'at' => IsoTimeRange::instantIn($streak['cards'][0]->settled_at ?? $since, $timezone),
                'ref' => SettledCards::ref($streak['cards'][0]),
                'rule_kind' => $streak['kind'],
                'area' => $streak['area'],
                'scope' => $streak['scope']->name(),
                'scope_id' => $streak['scope_id'],
                'for' => $streak['scope']->label($streak['scope_id']),
                'approved_in_row' => count($streak['cards']),
                'refs' => array_map(fn (Proposal $card) => SettledCards::ref($card), array_slice($streak['cards'], 0, $limit)),
                'result' => 'approved',
            ];
        }
        usort($rows, fn (array $a, array $b) => $a['at'] <=> $b['at']);

        return array_slice($rows, -$limit);
    }
}
