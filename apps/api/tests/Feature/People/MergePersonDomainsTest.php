<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\JobContact;
use App\Domain\Memories\Memory;
use App\Domain\People\Actions\MergePersons;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Appointments;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;

/*
 * Šev 1 (#1111): kroky sloučení lidí v doménách, které na člověka odkazují. Po sloučení patří
 * zakázky, kontakty zakázek, nabídnuté časy a paměť výslednému člověku, bez duplicit.
 */

function mergeDomains(Company $company, string $from, string $into): void
{
    $result = CompanyActions::run($company, new MergePersons($from, $into), actor: Actor::tradesman($company->id, (string) Str::uuid7()));

    expect($result->ok())->toBeTrue($result->reason ?? '');
}

/** @return list<array{job_id: string, person_id: string, note: string|null}> */
function mergeContacts(Company $company): array
{
    return CompanyContext::run($company->id, fn () => JobContact::query()->orderBy('job_id')->orderBy('person_id')
        ->get(['job_id', 'person_id', 'note'])->map(fn (JobContact $contact) => $contact->only(['job_id', 'person_id', 'note']))->all());
}

it('zakázky sloučeného dostanou výsledného zákazníka a posunou verzi', function () {
    $scene = Appointments::scene();
    $into = People::create($scene->company, 'Jana Horáková', '+420602000111');
    $version = Jobs::load($scene->company, $scene->jobId)->version;

    mergeDomains($scene->company, $scene->customerId, $into);

    $job = Jobs::load($scene->company, $scene->jobId);
    expect($job->customer_person_id)->toBe($into)
        ->and($job->version)->toBe($version + 1);
});

it('kontakty zakázek přejdou bez duplicit a zákazník nezůstane kontaktem vlastní zakázky', function () {
    $scene = Appointments::scene();
    $company = $scene->company;
    $from = People::create($company, 'Jana H.', '+420602000111');
    $into = People::create($company, 'Jana Horáková', '+420602000222');
    $both = Jobs::create($company, $scene->customerId, 'Obě jako kontakt');
    $only = Jobs::create($company, $scene->customerId, 'Jen sloučená');
    $own = Jobs::create($company, $into, 'Výsledná je zákaznicí');
    foreach ([[$both, $from, 'předseda'], [$both, $into, 'paní Horáková'], [$only, $from, 'klíče'], [$own, $from, null]] as [$job, $person, $note]) {
        expect(Jobs::run($company, new AddJobContact($job, $person, $note))->ok())->toBeTrue();
    }

    mergeDomains($company, $from, $into);

    $expected = [
        ['job_id' => $both, 'person_id' => $into, 'note' => 'paní Horáková'],
        ['job_id' => $only, 'person_id' => $into, 'note' => 'klíče'],
    ];
    usort($expected, fn (array $a, array $b) => $a['job_id'] <=> $b['job_id']);
    expect(mergeContacts($company))->toBe($expected);
});

it('kontakt na zakázce sloučeného zákazníka zmizí, když je to výsledný člověk', function () {
    $scene = Appointments::scene();
    $into = People::create($scene->company, 'Jana Horáková', '+420602000111');
    expect(Jobs::run($scene->company, new AddJobContact($scene->jobId, $into, 'manželka'))->ok())->toBeTrue();

    mergeDomains($scene->company, $scene->customerId, $into);

    expect(mergeContacts($scene->company))->toBe([])
        ->and(Jobs::load($scene->company, $scene->jobId)->customer_person_id)->toBe($into);
});

it('nabídnuté časy a paměť o sloučeném patří výslednému člověku', function () {
    $scene = Appointments::scene();
    $company = $scene->company;
    $into = People::create($company, 'Jana Horáková', '+420602000111');
    $message = CompanyContext::run($company->id, fn () => (string) DB::table('room_messages')->value('id'));
    CompanyActions::run($company, new InsertRow('time_offers', [
        'id' => (string) Str::uuid7(), 'company_id' => $company->id, 'person_id' => $scene->customerId, 'worker_user_id' => $scene->workerId,
        'message_id' => $message, 'kind' => 'survey', 'starts_at' => '2026-11-10 09:00:00+01', 'ends_at' => '2026-11-10 10:00:00+01',
        'offered_at' => '2026-11-09 10:00:00+01', 'hold_deadline' => '2026-11-09 12:00:00+01',
    ]));
    $memory = Memories::id(Memories::remember($company, 'Zvonit dvakrát, mají psa.', 'person', $scene->customerId));
    $forgotten = Memories::id(Memories::remember($company, 'Klíče jsou u sousedů.', 'person', $scene->customerId));
    Memories::forget($company, $forgotten);

    mergeDomains($company, $scene->customerId, $into);

    expect(CompanyContext::run($company->id, fn () => DB::table('time_offers')->pluck('person_id')->all()))->toBe([$into])
        ->and(CompanyContext::run($company->id, fn () => Memory::query()->whereIn('id', [$memory, $forgotten])->pluck('person_id')->unique()->values()->all()))->toBe([$into]);
});
