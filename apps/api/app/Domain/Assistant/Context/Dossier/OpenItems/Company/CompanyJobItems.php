<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Company;

use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Jobs\JobLookup;
use Carbon\CarbonImmutable;

/**
 * Otevřené zakázky celé firmy pro poradu (#263, ADR 0044): jeden řádek na věc ({@see CompanyJobRows}), od nejstarší.
 * Jen složka firmy (`company_wide`); u člověka a zakázky nic. Víc zakázek, než je `$limit`, složka nenese
 * (kolik jich je, říká `who.open_jobs`).
 */
final readonly class CompanyJobItems implements OpenItemSource
{
    public const string NAME = 'open_jobs';

    public function __construct(private JobLookup $jobs, private CompanyJobRows $rows) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        if (! isset($focus['company_wide'])) {
            return [];
        }

        return array_values($this->rows->of($this->jobs->open($limit), $now));
    }
}
