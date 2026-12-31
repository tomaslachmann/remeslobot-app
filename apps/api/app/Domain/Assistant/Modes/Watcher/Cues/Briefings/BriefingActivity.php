<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Briefings;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CuesCommand;
use App\Domain\Events\CueSubject;
use App\Domain\Scheduling\Activities\PlannedRun;
use App\Domain\Scheduling\Activities\ScheduledActivity;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/**
 * Ranní a večerní porada jako pravidelná činnost; dohodou vypnout nejde. Běh poradu založí jako podnět, tah nad ní pustí
 * {@see CuesCommand}. Vyřízené pozná {@see Briefings::upcoming()} z podnětů: změna pracovní doby může přidat i dřívější
 * den, než je ten naplánovaný.
 */
final readonly class BriefingActivity implements ScheduledActivity
{
    public function __construct(private Briefings $briefings, private Actions $actions) {}

    public function name(): string
    {
        return 'briefing';
    }

    public function next(CarbonImmutable $now, ?LocalDate $since): ?PlannedRun
    {
        $briefing = $this->briefings->upcoming($now);

        return $briefing === null ? null : new PlannedRun(LocalDate::fromString($briefing->localDate), CarbonImmutable::parse($briefing->dueAt), $briefing->sourceRef);
    }

    /** Jsou-li porady blízko sebe, může být na řadě i druhá: tu hned za touhle naplánuje {@see self::next()}. */
    public function run(PlannedRun $run): bool
    {
        $companyId = CompanyContext::active();
        $briefing = new RecordCue(CueSubject::COMPANY, $companyId, CueKind::Clock, (string) $run->ref, $run->at->toIso8601ZuluString('microsecond'), (string) $run->for);

        return $this->actions->run(Actor::system($companyId), $briefing)->ok();
    }
}
