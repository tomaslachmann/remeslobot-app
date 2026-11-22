<?php

use App\Domain\Appointments\Appointment;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;

/*
 * Čtení událostí na časové ose zakázek pro složku myšlení (`EventLog::ofJobs()`, #231 část 1a, review #1329 L2):
 * nejvýš `$limit` posledních událostí, od nejstarší, jen agregáty daného druhu a jen zadané zakázky.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

/**
 * @param  list<string>  $jobIds
 * @return list<StoredEvent>
 */
function jobEvents(Appointments $scene, array $jobIds, int $limit): array
{
    return CompanyContext::run($scene->company->id, fn () => app(EventLog::class)->ofJobs(Appointment::AGGREGATE, $jobIds, CarbonImmutable::parse('2026-11-01 00:00'), $limit));
}

it('nad stropem zůstanou nejnovější události, od nejstarší, jen termíny zadané zakázky', function () {
    $scene = Appointments::scene();
    $other = new Appointments($scene->company, $scene->workerId, $scene->customerId, Jobs::create($scene->company, $scene->customerId));
    $first = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $second = $scene->held($scene->tradesman(), Appointments::slot('2026-11-12 09:00'));
    $third = $scene->held($scene->tradesman(), Appointments::slot('2026-11-13 09:00'));
    $other->held($other->tradesman(), Appointments::slot('2026-11-14 09:00'));
    $foreign = CompanyContext::run($scene->company->id, fn () => DB::table('domain_events')->where('job_id', $scene->jobId)->where('aggregate_type', '!=', Appointment::AGGREGATE)->count());

    $events = jobEvents($scene, [$scene->jobId], 2);

    expect($foreign)->toBeGreaterThan(0)
        ->and(array_map(fn (StoredEvent $event) => $event->aggregateId, $events))->toBe([$second, $third])
        ->and($events[0]->seq)->toBeLessThan($events[1]->seq)
        ->and(array_unique(array_map(fn (StoredEvent $event) => $event->aggregateType, $events)))->toBe([Appointment::AGGREGATE])
        ->and(array_map(fn (StoredEvent $event) => $event->aggregateId, jobEvents($scene, [$scene->jobId], 10)))->toBe([$first, $second, $third])
        ->and(jobEvents($scene, [], 10))->toBe([]);
});
