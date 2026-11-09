<?php

use App\Domain\Actions\Outcome;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobSite;
use App\Domain\Jobs\JobStatus;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Místo realizace zakázky (#865, rozhodnutí v #818): neověřená adresa textem zákazníka, ověření
 * jen nabídnutým `place_id`, událost bez osobních údajů a izolace firem. Geocoding se tu nevolá,
 * návrhy i potvrzené `place_id` dává akci volající.
 */

/** Zakázka firmy bez místa realizace. */
function jobWithoutSite(Company $company): string
{
    return Jobs::create($company, People::create($company, 'Jan Novák', '777123456'));
}

it('uloží adresu zákazníka jako neověřenou a zapamatuje si nabídnutá místa', function () {
    [$a] = Companies::two();
    $jobId = jobWithoutSite($a);

    $result = Jobs::run($a, new SetJobSite($jobId, '  Dlouhá 12, Kolín ', offeredPlaceIds: ['place-kolin', 'place-kutna-hora', 'place-kolin']));

    $job = Jobs::load($a, $jobId);
    $events = Jobs::events($a);

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($result->data)->toMatchArray(['job_id' => $jobId, 'verified' => false, 'version' => 2])
        ->and($job->site()?->address)->toBe('Dlouhá 12, Kolín')
        ->and($job->site()?->placeId)->toBeNull()
        ->and($job->site()?->verified())->toBeFalse()
        ->and($job->offeredPlaceIds())->toBe(['place-kolin', 'place-kutna-hora'])
        ->and($events[1]['type'])->toBe('job.site_set')
        ->and($events[1]['aggregate_id'])->toBe($jobId)
        ->and($events[1]['payload'])->toBe(['verified' => false])
        ->and($events)->toContainNoPersonalData(['Dlouhá 12, Kolín', 'Dlouhá', 'Kolín', 'place-kolin', 'place-kutna-hora']);
});

it('nabídnutým místem adresu ověří: text zákazníka zůstane, přibude place_id a nabídka končí', function () {
    [$a] = Companies::two();
    $jobId = jobWithoutSite($a);
    Jobs::run($a, new SetJobSite($jobId, 'Dlouhá 12, Kolín', offeredPlaceIds: ['place-kolin', 'place-kutna-hora']));

    $result = Jobs::run($a, new SetJobSite($jobId, null, 'place-kolin'));

    $job = Jobs::load($a, $jobId);
    $events = Jobs::events($a);

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($result->data)->toMatchArray(['verified' => true, 'version' => 3])
        ->and($job->site()?->address)->toBe('Dlouhá 12, Kolín')
        ->and($job->site()?->placeId)->toBe('place-kolin')
        ->and($job->site()?->verified())->toBeTrue()
        ->and($job->offeredPlaceIds())->toBe([])
        ->and($events[2]['payload'])->toBe(['verified' => true])
        ->and($events)->toContainNoPersonalData(['Dlouhá 12, Kolín', 'place-kolin']);
});

it('místo, které k adrese zakázky nikdo nenabídl, neověří a nic nezmění', function (array $offered, string $placeId) {
    [$a] = Companies::two();
    $jobId = jobWithoutSite($a);
    Jobs::run($a, new SetJobSite($jobId, 'Dlouhá 12, Kolín', offeredPlaceIds: $offered));

    $result = Jobs::run($a, new SetJobSite($jobId, null, $placeId));

    $job = Jobs::load($a, $jobId);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe('place_not_offered')
        ->and($job->site()?->address)->toBe('Dlouhá 12, Kolín')
        ->and($job->site()?->verified())->toBeFalse()
        ->and($job->offeredPlaceIds())->toBe($offered)
        ->and($job->version)->toBe(2)
        ->and(Jobs::events($a))->toHaveCount(2);
})->with([
    'jiné místo než nabídnutá' => [['place-kolin'], 'place-hrad'],
    'adresa bez nabídky' => [[], 'place-kolin'],
    'prázdné place_id' => [['place-kolin'], ' '],
]);

it('ověřit podruhé týmž místem nic nemění, jiným místem už nejde', function () {
    [$a] = Companies::two();
    $jobId = jobWithoutSite($a);
    Jobs::run($a, new SetJobSite($jobId, 'Dlouhá 12, Kolín', offeredPlaceIds: ['place-kolin', 'place-kutna-hora']));
    Jobs::run($a, new SetJobSite($jobId, null, 'place-kolin'));

    $again = Jobs::run($a, new SetJobSite($jobId, null, 'place-kolin'));
    $other = Jobs::run($a, new SetJobSite($jobId, null, 'place-kutna-hora'));

    $job = Jobs::load($a, $jobId);

    expect($again->outcome)->toBe(Outcome::Ok)
        ->and($again->data)->toMatchArray(['job_id' => $jobId, 'verified' => true, 'version' => 3])
        ->and($other->outcome)->toBe(Outcome::Rejected)
        ->and($other->data['code'])->toBe('place_not_offered')
        ->and($job->site())->toEqual(new JobSite('Dlouhá 12, Kolín', 'place-kolin'))
        ->and($job->version)->toBe(3)
        ->and(Jobs::events($a))->toHaveCount(3);
});

it('nová adresa bez místa dřívější ověření i nabídku nahradí', function () {
    [$a] = Companies::two();
    $jobId = jobWithoutSite($a);
    Jobs::run($a, new SetJobSite($jobId, 'Dlouhá 12, Kolín', offeredPlaceIds: ['place-kolin']));
    Jobs::run($a, new SetJobSite($jobId, null, 'place-kolin'));

    $result = Jobs::run($a, new SetJobSite($jobId, 'chata za lesem u Sázavy'));

    $job = Jobs::load($a, $jobId);

    expect($result->data['verified'])->toBeFalse()
        ->and($job->site())->toEqual(new JobSite('chata za lesem u Sázavy'))
        ->and($job->offeredPlaceIds())->toBe([])
        ->and($job->version)->toBe(4);
});

it('adresu spolu s místem odmítne: nová adresa nedostane polohu té staré', function (?string $address, ?string $placeId) {
    [$a] = Companies::two();
    $jobId = jobWithoutSite($a);
    Jobs::run($a, new SetJobSite($jobId, 'Dlouhá 12, Kolín', offeredPlaceIds: ['place-kolin']));

    $result = Jobs::run($a, new SetJobSite($jobId, $address, $placeId));

    $job = Jobs::load($a, $jobId);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe('invalid_job_site')
        ->and($job->site())->toEqual(new JobSite('Dlouhá 12, Kolín'))
        ->and($job->offeredPlaceIds())->toBe(['place-kolin'])
        ->and($job->version)->toBe(2)
        ->and(Jobs::events($a))->toHaveCount(2);
})->with([
    'nový text se starým místem' => ['Lesní 5, Sázava', 'place-kolin'],
    'stejný text s místem' => ['Dlouhá 12, Kolín', 'place-kolin'],
    'ani adresa, ani místo' => [null, null],
]);

it('stejný text znovu nic nemění: ověřené místo zůstane ověřené, bez verze a události', function () {
    [$a] = Companies::two();
    $jobId = jobWithoutSite($a);
    Jobs::run($a, new SetJobSite($jobId, 'Dlouhá 12, Kolín', offeredPlaceIds: ['place-kolin']));
    Jobs::run($a, new SetJobSite($jobId, null, 'place-kolin'));

    $result = Jobs::run($a, new SetJobSite($jobId, ' Dlouhá 12, Kolín ', offeredPlaceIds: ['place-jine']));

    $job = Jobs::load($a, $jobId);

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($result->data)->toMatchArray(['job_id' => $jobId, 'verified' => true, 'version' => 3])
        ->and($job->site())->toEqual(new JobSite('Dlouhá 12, Kolín', 'place-kolin'))
        ->and($job->offeredPlaceIds())->toBe([])
        ->and($job->version)->toBe(3)
        ->and(Jobs::events($a))->toHaveCount(3);
});

it('stejný text u neověřeného místa s novou, jinou nabídkou nabídku nahradí', function () {
    [$a] = Companies::two();
    $jobId = jobWithoutSite($a);
    Jobs::run($a, new SetJobSite($jobId, 'Dlouhá 12, Kolín', offeredPlaceIds: ['place-kolin']));

    $result = Jobs::run($a, new SetJobSite($jobId, 'Dlouhá 12, Kolín', offeredPlaceIds: ['place-jine', 'place-kolin']));

    $job = Jobs::load($a, $jobId);
    $events = Jobs::events($a);

    expect($result->data)->toMatchArray(['verified' => false, 'version' => 3])
        ->and($job->site())->toEqual(new JobSite('Dlouhá 12, Kolín'))
        ->and($job->offeredPlaceIds())->toBe(['place-jine', 'place-kolin'])
        ->and($events)->toHaveCount(3)
        ->and($events[2]['payload'])->toBe(['verified' => false]);
});

it('stejný text u neověřeného místa bez nové nabídky nic nemění', function (array $offered) {
    [$a] = Companies::two();
    $jobId = jobWithoutSite($a);
    Jobs::run($a, new SetJobSite($jobId, 'Dlouhá 12, Kolín', offeredPlaceIds: ['place-kolin', 'place-kutna-hora']));

    $result = Jobs::run($a, new SetJobSite($jobId, 'Dlouhá 12, Kolín', offeredPlaceIds: $offered));

    $job = Jobs::load($a, $jobId);

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($result->data)->toMatchArray(['verified' => false, 'version' => 2])
        ->and($job->offeredPlaceIds())->toBe(['place-kolin', 'place-kutna-hora'])
        ->and($job->version)->toBe(2)
        ->and(Jobs::events($a))->toHaveCount(2);
})->with([
    'prázdná nabídka (výpadek geocodingu)' => [[]],
    'stejná nabídka' => [['place-kolin', 'place-kutna-hora']],
    'stejná nabídka v jiném pořadí' => [['place-kutna-hora', 'place-kolin']],
]);

it('uzavřená zakázka místo realizace nemění', function (?string $address, ?string $placeId) {
    [$a] = Companies::two();
    $jobId = jobWithoutSite($a);
    Jobs::run($a, new SetJobSite($jobId, 'Dlouhá 12, Kolín', offeredPlaceIds: ['place-kolin']));
    Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::Lost, CloseReason::Price));

    $result = Jobs::run($a, new SetJobSite($jobId, $address, $placeId));

    $job = Jobs::load($a, $jobId);

    expect($job->status)->toBe(JobStatus::Lost)
        ->and($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe('job_closed')
        ->and($job->site())->toEqual(new JobSite('Dlouhá 12, Kolín'))
        ->and($job->offeredPlaceIds())->toBe(['place-kolin'])
        ->and($job->version)->toBe(3);
})->with(['nová adresa' => ['Lesní 5, Sázava', null], 'ověření nabídnutým místem' => [null, 'place-kolin']]);

it('adresu, kterou uložit nejde, odmítne a zakázku nechá být', function (string $address, array $offered, string $code) {
    [$a] = Companies::two();
    $jobId = jobWithoutSite($a);

    $result = Jobs::run($a, new SetJobSite($jobId, $address, offeredPlaceIds: $offered));

    $job = Jobs::load($a, $jobId);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe($code)
        ->and($job->site())->toBeNull()
        ->and($job->version)->toBe(1)
        ->and(Jobs::events($a))->toHaveCount(1);
})->with([
    'prázdná adresa' => ["  \n ", [], 'invalid_job_site'],
    'přerostlá adresa' => [str_repeat('a', SetJobSite::MAX_ADDRESS_LENGTH + 1), [], 'invalid_job_site'],
    'prázdné nabídnuté místo' => ['Dlouhá 12, Kolín', ['place-kolin', ''], 'invalid_offered_places'],
    'nabídnuté místo není text' => ['Dlouhá 12, Kolín', ['place-kolin', 123], 'invalid_offered_places'],
    'nabídnuté místo je seznam' => ['Dlouhá 12, Kolín', [['place-kolin']], 'invalid_offered_places'],
    'přerostlé nabídnuté místo' => ['Dlouhá 12, Kolín', [str_repeat('p', 513)], 'invalid_offered_places'],
    'příliš mnoho nabídnutých míst' => ['Dlouhá 12, Kolín', array_map(fn (int $i) => "place-{$i}", range(0, SetJobSite::MAX_OFFERED_PLACES)), 'invalid_offered_places'],
]);

it('adresa i nabídka přesně na hranici mezí projdou', function () {
    [$a] = Companies::two();
    $jobId = jobWithoutSite($a);
    $address = str_repeat('a', SetJobSite::MAX_ADDRESS_LENGTH);
    $offered = [str_repeat('p', 512), ...array_map(fn (int $i) => "place-{$i}", range(2, SetJobSite::MAX_OFFERED_PLACES))];

    $result = Jobs::run($a, new SetJobSite($jobId, $address, offeredPlaceIds: $offered));

    $job = Jobs::load($a, $jobId);

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($job->site())->toEqual(new JobSite($address))
        ->and($job->offeredPlaceIds())->toBe($offered)
        ->and($offered)->toHaveCount(SetJobSite::MAX_OFFERED_PLACES);
});

it('adresa spolu s místem je vada příkazu i u uzavřené zakázky', function () {
    [$a] = Companies::two();
    $jobId = jobWithoutSite($a);
    Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::Lost, CloseReason::Price));

    $both = Jobs::run($a, new SetJobSite($jobId, 'Dlouhá 12, Kolín', 'place-kolin'));
    $neither = Jobs::run($a, new SetJobSite($jobId, null));

    expect([$both->data['code'], $neither->data['code']])->toBe(['invalid_job_site', 'invalid_job_site'])
        ->and(Jobs::load($a, $jobId)->site())->toBeNull();
});

it('opakovaný příkaz se stejným klíčem místo nezapíše podruhé', function () {
    [$a] = Companies::two();
    $jobId = jobWithoutSite($a);
    $action = new SetJobSite($jobId, 'Dlouhá 12, Kolín', offeredPlaceIds: ['place-kolin']);

    $first = Jobs::run($a, $action, 'site-1');
    $second = Jobs::run($a, $action, 'site-1');

    expect($first->outcome)->toBe(Outcome::Ok)
        ->and($second->data['version'])->toBe(2)
        ->and(Jobs::load($a, $jobId)->version)->toBe(2)
        ->and(Jobs::events($a))->toHaveCount(2);
});

it('při založení zakázky ověřené místo nevznikne', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jan Novák', '777123456');

    $result = Jobs::run($a, new CreateJob($customer, 'Koupelna', new JobSite('Dlouhá 12, Kolín', 'place-kolin')));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe('invalid_job_site')
        ->and(Jobs::count($a))->toBe(0);
});

it('firma B místo zakázky firmy A nenastaví ani neověří: 404', function (?string $address, ?string $placeId) {
    [$a, $b] = Companies::two();
    $jobId = jobWithoutSite($a);
    Jobs::run($a, new SetJobSite($jobId, 'Dlouhá 12, Kolín', offeredPlaceIds: ['place-kolin']));

    expect(fn () => Jobs::run($b, new SetJobSite($jobId, $address, $placeId)))->toThrow(ModelNotFoundException::class)
        ->and(Jobs::load($a, $jobId)->site())->toEqual(new JobSite('Dlouhá 12, Kolín'))
        ->and(Jobs::load($a, $jobId)->offeredPlaceIds())->toBe(['place-kolin'])
        ->and(Jobs::events($b))->toBe([]);
})->with(['nová adresa' => ['Podvržená 1, Brno', null], 'nabídnutým místem firmy A' => [null, 'place-kolin']]);

it('databáze nepustí ověřené místo bez adresy ani spolu s nabídkou', function (string $set) {
    [$a] = Companies::two();
    $jobId = jobWithoutSite($a);

    expect(fn () => Jobs::run($a, new RunStatement("update jobs set {$set} where id = ?", [$jobId])))
        ->toThrow(QueryException::class, 'check constraint');
})->with([
    'místo bez adresy' => ["job_site_place_id = 'place-kolin'"],
    'nabídka bez adresy' => ["job_site_offered_place_ids = '[\"place-kolin\"]'"],
    'prázdné místo' => ["job_site_address = 'Dlouhá 12', job_site_place_id = ' '"],
    'místo i nabídka' => ["job_site_address = 'Dlouhá 12', job_site_place_id = 'place-kolin', job_site_offered_place_ids = '[\"place-kolin\"]'"],
    'nabídka není seznam' => ["job_site_address = 'Dlouhá 12', job_site_offered_place_ids = '{}'"],
]);
