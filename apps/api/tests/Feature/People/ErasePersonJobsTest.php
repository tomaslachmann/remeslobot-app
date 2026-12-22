<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\Actions\RenameJob;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Merge\UnmergedPerson;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Šev 1 (#296, díl B2): krok výmazu zakázek přes `ErasePerson` a stráž zápisu k zakázce vymazaného zákazníka.
 *
 * | Data nebo zápis | Po výmazu zákazníka |
 * |---|---|
 * | adresa, místa z geocodingu, poznámka k uzavření, zápis poptávky, i u zakázky sloučeného | smazané |
 * | název zakázky | neutrální text |
 * | stav a důvod uzavření | beze změny |
 * | poznámky kontaktních osob jeho zakázky | smazané, osoby zůstanou |
 * | poznámka u zakázky, kde je jen kontaktní osobou | smazaná, zakázka beze změny |
 * | nový název, adresa, zápis poptávky, poznámka k uzavření nebo ke kontaktu, dohoda | `person_erased` |
 * | změna stavu bez poznámky | projde |
 * | zakázka jiného zákazníka, jiná firma | beze změny |
 */

function eraseJobCustomer(Company $company, string $personId): void
{
    $result = CompanyActions::run($company, new ErasePerson($personId), actor: Actor::tradesman($company->id, (string) Str::uuid7()));

    expect($result->ok())->toBeTrue($result->reason ?? '');
}

function onJob(Company $company, Action $action): Result
{
    return Jobs::asTradesman($company, $action);
}

/** Zakázka se vším volným textem, který drží, zatím otevřená. */
function wordyJob(Company $company, string $customer): string
{
    $job = Jobs::create($company, $customer, 'Koupelna Horáková');
    foreach ([
        new SetJobSite($job, 'Lipová 12, Kolín', offeredPlaceIds: ['place-1', 'place-2']),
        new KeepEnquiryBrief($job, 'Horáková chce koupelnu.', 'Horáková pošle fotky.', BriefSide::Customer),
        new KeepEnquiryBrief($job, 'Horáková platí pozdě.', '', BriefSide::Company),
    ] as $action) {
        expect(onJob($company, $action)->ok())->toBeTrue($action::class);
    }

    return $job;
}

/** Zakázky, jejich kontakty a zápisy poptávky, jak leží v databázi firmy. */
function jobRows(Company $company): array
{
    return CompanyContext::run($company->id, fn () => array_map(
        fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all(),
        ['jobs' => 'jobs', 'contacts' => 'job_contacts', 'briefs' => 'enquiry_briefs'],
    ));
}

it('zakázkám vymazaného i sloučeného zmizí volný text a adresa, stav a důvod zůstanou', function () {
    [$a, $b] = Companies::two();
    $from = People::create($a, 'Jana H.', '+420777000222');
    $into = People::create($a, 'Jana Horáková', '+420777000111');
    $jobs = [wordyJob($a, $from), wordyJob($a, $into)];
    expect(onJob($a, new SetJobSite($jobs[1], null, 'place-1'))->ok())->toBeTrue();
    $closed = onJob($a, new OverrideJobStatus($jobs[1], JobStatus::Lost, Jobs::load($a, $jobs[1])->version, CloseReason::Price, 'Horáková našla levnějšího.'));
    expect($closed->ok())->toBeTrue($closed->reason ?? '');
    $husband = People::create($a, 'Petr Horák', '+420777000333');
    expect(onJob($a, new AddJobContact($jobs[0], $husband, 'manžel Horákové'))->ok())->toBeTrue();
    wordyJob($b, People::create($b, 'Jana Horáková', '+420777000111'));
    $theirsBefore = jobRows($b);
    People::merge($a, $from, $into);
    $versions = array_map(fn (string $job) => Jobs::load($a, $job)->version, $jobs);

    eraseJobCustomer($a, $into);

    foreach ($jobs as $index => $id) {
        expect(Jobs::load($a, $id)->only(['title', 'job_site_address', 'job_site_place_id', 'job_site_offered_place_ids', 'close_note', 'customer_person_id', 'version']))->toBe([
            'title' => 'Zakázka', 'job_site_address' => null, 'job_site_place_id' => null, 'job_site_offered_place_ids' => null,
            'close_note' => null, 'customer_person_id' => $into, 'version' => $versions[$index] + 1,
        ]);
    }
    expect(jobRows($a)['briefs'])->toBe([])
        ->and(array_column(jobRows($a)['contacts'], 'note', 'person_id'))->toBe([$husband => null])
        ->and(Jobs::load($a, $jobs[0])->status)->toBe(JobStatus::Enquiry)
        ->and(Jobs::load($a, $jobs[1])->status)->toBe(JobStatus::Lost)
        ->and(Jobs::load($a, $jobs[1])->close_reason)->toBe(CloseReason::Price)
        ->and(jobRows($b))->toBe($theirsBefore);
});

it('kde je vymazaný jen kontaktní osobou, zmizí poznámka k němu a zakázka zůstane', function () {
    [$a] = Companies::two();
    $erased = People::create($a, 'Jana Horáková', '+420777000111');
    $neighbour = People::create($a, 'Eva Tichá', '+420777000333');
    $job = wordyJob($a, People::create($a, 'Petr Malý', '+420777000222'));
    expect(onJob($a, new AddJobContact($job, $erased, 'manželka'))->ok())->toBeTrue()
        ->and(onJob($a, new AddJobContact($job, $neighbour, 'má klíče'))->ok())->toBeTrue();
    $before = jobRows($a);

    eraseJobCustomer($a, $erased);

    $after = jobRows($a);
    expect(array_column($after['contacts'], 'note', 'person_id'))->toEqual([$erased => null, $neighbour => 'má klíče'])
        ->and([$after['jobs'], $after['briefs']])->toBe([$before['jobs'], $before['briefs']]);
});

it('volný text ani adresa se k zakázce vymazaného nezapíšou', function (Closure $action) {
    [$a] = Companies::two();
    $erased = People::create($a, 'Jana Horáková', '+420777000111');
    $job = wordyJob($a, $erased);
    eraseJobCustomer($a, $erased);
    $before = jobRows($a);

    $result = onJob($a, $action($job, Jobs::load($a, $job)->version));

    expect($result->rejectionCode(''))->toBe(UnmergedPerson::ERASED)
        ->and(jobRows($a))->toBe($before);
})->with([
    'název' => [fn (string $job, int $version) => new RenameJob($job, 'Koupelna Horáková', $version)],
    'adresa' => [fn (string $job) => new SetJobSite($job, 'Lipová 12, Kolín')],
    'místo z geocodingu' => [fn (string $job) => new SetJobSite($job, null, 'place-1')],
    'zápis poptávky' => [fn (string $job) => new KeepEnquiryBrief($job, 'Horáková chce koupelnu.', '', BriefSide::Customer)],
    'poznámka k uzavření' => [fn (string $job, int $version) => new OverrideJobStatus($job, JobStatus::Lost, $version, CloseReason::Price, 'Horáková našla levnějšího.')],
]);

it('kontaktní osoba se k zakázce vymazaného připojí jen bez poznámky', function () {
    [$a] = Companies::two();
    $erased = People::create($a, 'Jana Horáková', '+420777000111');
    $husband = People::create($a, 'Petr Horák', '+420777000222');
    $job = wordyJob($a, $erased);
    eraseJobCustomer($a, $erased);

    expect(onJob($a, new AddJobContact($job, $husband, 'manžel Horákové'))->rejectionCode(''))->toBe(UnmergedPerson::ERASED)
        ->and(jobRows($a)['contacts'])->toBe([])
        ->and(onJob($a, new AddJobContact($job, $husband))->ok())->toBeTrue();
});

it('poznámku k uzavření odmítne i automatický přechod', function () {
    [$a] = Companies::two();
    $erased = People::create($a, 'Jana Horáková', '+420777000111');
    $job = wordyJob($a, $erased);
    eraseJobCustomer($a, $erased);

    $result = CompanyActions::run($a, new AdvanceJobStatus($job, JobStatus::Lost, CloseReason::Price, 'Horáková našla levnějšího.'));

    expect($result->rejectionCode(''))->toBe(UnmergedPerson::ERASED)
        ->and(Jobs::load($a, $job)->status)->toBe(JobStatus::Enquiry);
});

it('dohoda k zakázce vymazaného nevznikne, k zakázce jiného zákazníka ano', function () {
    [$a] = Companies::two();
    $erased = People::create($a, 'Jana Horáková', '+420777000111');
    $job = Jobs::create($a, $erased);
    $otherJob = Jobs::create($a, People::create($a, 'Petr Malý', '+420777000222'));
    eraseJobCustomer($a, $erased);

    expect(Rules::agree($a, 'free', 'job', $job, 'Paní Horákové vykej.')->rejectionCode(''))->toBe(UnmergedPerson::ERASED)
        ->and(Rules::count($a))->toBe(0)
        ->and(Rules::agree($a, 'free', 'job', $otherJob, 'U Petra piš krátce.')->ok())->toBeTrue();
});

it('stav zakázky vymazaného měnit jde, bez poznámky', function () {
    [$a] = Companies::two();
    $erased = People::create($a, 'Jana Horáková', '+420777000111');
    $job = wordyJob($a, $erased);
    eraseJobCustomer($a, $erased);

    $result = onJob($a, new OverrideJobStatus($job, JobStatus::Lost, Jobs::load($a, $job)->version, CloseReason::Price));

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and(Jobs::load($a, $job)->status)->toBe(JobStatus::Lost);
});
