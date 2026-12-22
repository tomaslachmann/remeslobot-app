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
 * Postřeh „tolik návrhů v oblasti jsi schválil za sebou“ (#264): fakt, o který Bára opře nabídku vyšší samostatnosti
 * (`propose_rule`, druh `autonomy`, důkaz `refs`). Řádek je oblast samostatnosti, ve které řemeslník v období složky
 * schválil aspoň {@see ApprovalStreaks::MINIMUM} návrhů za sebou a žádný mezi nimi nezamítl ({@see ApprovalStreaks}):
 * počet, odkazy na ty karty a čas posledního schválení. Jestli a kdy dohodu nabídne, rozhodne Bára; řádek neříká, co
 * z něj plyne. Jen ve složce firmy (porada), jako `card_results`.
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
        foreach ($this->streaks->byArea($since) as $area => $cards) {
            if (count($cards) < ApprovalStreaks::MINIMUM) {
                continue;
            }
            $rows[] = [
                'at' => IsoTimeRange::instantIn($cards[0]->settled_at ?? $since, $timezone),
                'ref' => SettledCards::ref($cards[0]),
                'area' => (string) $area,
                'approved_in_row' => count($cards),
                'refs' => array_map(fn (Proposal $card) => SettledCards::ref($card), array_slice($cards, 0, $limit)),
                'result' => 'approved',
            ];
        }
        usort($rows, fn (array $a, array $b) => $a['at'] <=> $b['at']);

        return array_slice($rows, -$limit);
    }
}
