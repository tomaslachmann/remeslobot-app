<?php

namespace App\Domain\Memories\Learned;

use App\Domain\Rules\Book\RuleBook;
use App\Domain\Rules\Book\RuleBookEntry;
use App\Domain\Rules\RuleOrigin;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Dohody, které Bára za týden navrhla a řemeslník potvrdil (#1222: „vše v jednom přehledu“ vedle
 * pamětí v {@see LearnedWeek}). Je to dohoda s původem `proposal` (karta `learning`, #1214), jejíž
 * verze začala platit v týdnu; co řemeslník mezitím vypnul nebo nahradil, mezi nimi není ani zpětně.
 * Čte z {@see RuleBook}, tedy ze stejného místa, které říká, co platí. Dohody jsou firmy, ne člena:
 * každý člen dostane stejné.
 * TODO(#596): po zavedení rolí omezit dohody s rozsahem člověk a zakázka (popisek nese jméno zákazníka).
 */
final readonly class LearnedAgreements
{
    public function __construct(private RuleBook $book) {}

    /**
     * ID verzí dohod z návrhu Báry, které začaly platit v týdnu a platí pořád, od nejstarší.
     *
     * @param  array{from: CarbonImmutable, until: CarbonImmutable}  $week
     * @return list<string>
     */
    public function learned(array $week): array
    {
        $entries = array_values(array_filter($this->book->entries(), fn (RuleBookEntry $entry): bool => $entry->rule->origin === RuleOrigin::Proposal
            && $entry->rule->validFrom !== null && $entry->rule->validFrom >= $week['from'] && $entry->rule->validFrom < $week['until']));
        usort($entries, fn (RuleBookEntry $a, RuleBookEntry $b): int => [$a->rule->validFrom, $a->rule->versionId] <=> [$b->rule->validFrom, $b->rule->versionId]);

        return array_map(fn (RuleBookEntry $entry): string => (string) $entry->rule->versionId, $entries);
    }

    /**
     * Z verzí `$ids` ty, které pořád platí, jako položky shrnutí v pořadí `$ids`: ID verze, věta
     * dohody beze změny, pro koho platí a kdy začala platit (čas v pásmu firmy).
     *
     * @param  list<string>  $ids
     * @return list<array{id: string, sentence: string, scope: string, agreed_at: string}>
     */
    public function held(array $ids, Timezone $timezone): array
    {
        if ($ids === []) {
            return [];
        }
        $byId = [];
        foreach ($this->book->entries() as $entry) {
            $byId[(string) $entry->rule->versionId] = $entry;
        }

        $held = [];
        foreach ($ids as $id) {
            $entry = $byId[$id] ?? null;
            if ($entry !== null && $entry->rule->validFrom !== null) {
                $held[] = ['id' => $id, 'sentence' => $entry->rule->sentence, 'scope' => $entry->scopeLabel, 'agreed_at' => IsoTimeRange::instantIn($entry->rule->validFrom, $timezone)];
            }
        }

        return $held;
    }
}
