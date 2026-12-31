<?php

namespace Tests\Support\Assistant;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Briefings\Briefings;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Tests\Support\CompanyActions;

/** Porada firmy (#263) v testu: podnět `clock`, jak ho zakládá plánovač, a běh porady, jak ho pustí job. */
final class BriefingTurns
{
    /** Založí dnešní poradu `$period` (`morning`, `evening`), na kterou teď přišel čas; vrátí ID podnětu. */
    public static function start(Company $company, string $period = 'morning'): string
    {
        $record = CompanyContext::run($company->id, fn () => app(Briefings::class)->upcoming(now()->toImmutable()));
        assert($record instanceof RecordCue && str_starts_with($record->sourceRef, "briefing:{$period}:") && CarbonImmutable::parse($record->dueAt) <= now(), "Porada {$period} teď není na řadě.");

        return (string) CompanyActions::run($company, $record)->data['cue_id'];
    }

    /** Jeden běh porady nad firmou. */
    public static function run(Company $company): void
    {
        app(AssistantTurns::class)->run($company->id, CueSubject::COMPANY, $company->id, AssistantMode::Watcher);
    }
}
