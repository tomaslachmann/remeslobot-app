<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Company;

use App\Domain\Assistant\Context\Dossier\DecisionLine;
use App\Domain\Assistant\Context\Dossier\DossierDecisions;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use Carbon\CarbonImmutable;

/**
 * Rozhodnutí myslících tahů nad čímkoli ve firmě od poslední porady (#263): kde Bára mlčela a kde si řekla
 * „podívám se znovu“. Porada podle nich pozná, co má dnes zkontrolovat. „Od poslední porady“ sedí ráno
 * i večer (a po víkendu nebo svátku nic nechybí); první porada bere posledních 24 hodin. Jen složka firmy
 * (`company_wide`).
 */
final readonly class DecisionsSinceBriefing implements OpenItemSource
{
    public const string NAME = 'decisions_since_last_briefing';

    /** Co bere porada, která žádnou předchozí nemá. */
    private const int FIRST_BRIEFING_HOURS = 24;

    public function __construct(private DossierDecisions $decisions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        if (! isset($focus['company_wide'])) {
            return [];
        }
        $timezone = Company::current()->timezone;

        return array_map(fn (array $row) => [
            'subject_type' => $row['subject_type'],
            'subject_id' => $row['subject_id'],
            ...DecisionLine::of($row['decision'], $timezone),
        ], $this->decisions->sinceLast(CueSubject::COMPANY, $now, $now->subHours(self::FIRST_BRIEFING_HOURS), $limit));
    }
}
