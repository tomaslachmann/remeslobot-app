<?php

namespace App\Domain\Assistant\Context\Dossier\Observations;

use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Proposals\Proposal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Karty, ze kterých čtou postřehy nad kartami (#1216): vyřízené od začátku období, u místnosti a zakázky nad jejím
 * subjektem i pod spojenými ID (jako `settled_cards`), u firmy (`company_wide`, porada) všechny karty firmy. Čte ve
 * firmě z `CompanyContext::run()` volajícího.
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final class FocusedCards
{
    /**
     * Dotaz na vyřízené karty ohniska od `$since`, nejnovější první; `null`, když se karty subjektu netýkají.
     *
     * @param  Focus  $focus
     * @return Builder<Proposal>|null
     */
    public static function settled(array $focus, CarbonImmutable $since): ?Builder
    {
        $subject = $focus['proposal_subject'];
        $wide = ($focus['company_wide'] ?? false) === true;
        if ($subject === null && ! $wide) {
            return null;
        }

        return Proposal::query()
            ->when(! $wide, fn (Builder $query) => $query->where('subject_type', $subject?->type)->whereIn('subject_id', $focus['subject_ids']))
            ->whereNotNull('outcome')
            ->where('settled_at', '>=', $since->format('Y-m-d H:i:s.uP'))
            ->orderByDesc('settled_at')->orderByDesc('id');
    }

    /** Adresa karty v řádku postřehu. */
    public static function address(Proposal $card): string
    {
        return (new RecordAddress(ObservationSource::CARD, $card->id))->toString();
    }
}
