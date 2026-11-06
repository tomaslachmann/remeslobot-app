<?php

use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Events\LinkedTestEvent;
use Tests\Support\Events\RecordEvent;
use Tests\Support\Events\TestEvent;
use Tests\Support\Events\TestEvents;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Typované vazby události (ADR 0038): vazbu deklaruje typ události přes `LinksAggregates`,
 * log ji jen zapíše. Typ registrovaný jen v testu tak nese vazbu na zakázku, aniž by jádro
 * logu o zakázkách cokoli vědělo.
 */

beforeEach(fn () => TestEvents::register());

function loggedEvent(string $companyId, string $type): stdClass
{
    $row = CompanyContext::run($companyId, fn () => DB::table('domain_events')->where('type', $type)->first());

    return $row instanceof stdClass ? $row : throw new UnexpectedValueException("Událost {$type} v logu není.");
}

it('událost jiného agregátu nese vazbu na zakázku, kterou deklaruje její typ', function () {
    [$a] = Companies::two();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    $quoteId = (string) Str::uuid7();

    Jobs::run($a, new RecordEvent(LinkedTestEvent::class, $quoteId, ['job_id' => $jobId]));
    Jobs::run($a, new RecordEvent(TestEvent::class, $quoteId, ['value' => 1]));

    $linked = loggedEvent($a->id, 'test.linked');
    expect($linked->aggregate_type)->toBe('quote')
        ->and($linked->aggregate_id)->toBe($quoteId)
        ->and($linked->job_id)->toBe($jobId)
        ->and(loggedEvent($a->id, 'test.happened')->job_id)->toBeNull();
});

it('vazba nesmí přepsat vlastní sloupec logu', function () {
    [$a] = Companies::two();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    LinkedTestEvent::$column = 'company_id';

    expect(fn () => Jobs::run($a, new RecordEvent(LinkedTestEvent::class, (string) Str::uuid7(), ['job_id' => $jobId])))
        ->toThrow(LogicException::class, 'nesmí přepsat sloupec logu: company_id');
});
