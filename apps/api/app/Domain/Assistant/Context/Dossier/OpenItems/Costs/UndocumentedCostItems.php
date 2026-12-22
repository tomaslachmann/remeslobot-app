<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Costs;

use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\OpenItems\NotShown;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Costs\Cost;
use App\Domain\Documents\Totals\SpokenAmount;
use Carbon\CarbonImmutable;

/**
 * Nedoložené náklady zakázky ve složce (#1550, story #65 UC-10): platný náklad bez dokladu, o kterém řemeslník neřekl,
 * že doklad nemá (`no_receipt`). Jen fakta: jestli a kdy se na doklad zeptat, posoudí Bára (ADR 0044). Režie, složka
 * člověka a firmy nic.
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class UndocumentedCostItems implements OpenItemSource
{
    public const string NAME = 'undocumented_costs';

    /** Pole poslední položky: kolik dalších nákladů do složky patří, ale nevešlo se. */
    public const string NOT_SHOWN = 'more_costs_not_shown';

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        if ($focus['job_id'] === null) {
            return [];
        }
        $costs = Cost::query()->where('job_id', $focus['job_id'])->whereNull('cancelled_at')->whereNull('file_id')->where('no_receipt', false)
            ->orderBy('purchased_on')->orderBy('id')->get();

        return NotShown::mark(array_values($costs->take($limit)->map(fn (Cost $cost): array => [
            'cost_id' => $cost->id,
            ...($cost->description === null ? [] : Dossier::shortened('description', $cost->description)),
            ...($cost->purchased_on === null ? [] : ['purchased_on' => $cost->purchased_on]),
            ...($cost->total === null || $cost->currency === null ? [] : ['amount' => SpokenAmount::of($cost->total, $cost->currency)]),
        ])->all()), $costs->count(), self::NOT_SHOWN);
    }
}
