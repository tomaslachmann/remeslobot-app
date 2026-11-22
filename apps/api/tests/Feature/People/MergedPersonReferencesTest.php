<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Company\Company;
use App\Domain\Files\FileCustomer;
use App\Domain\Files\Internal\Actions\ReserveFile;
use App\Domain\Files\Origin;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\Actions\OpenEnquiry;
use App\Domain\Jobs\Actions\RemoveJobContact;
use App\Domain\Jobs\JobSources;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Memories\MemoryKind;
use App\Domain\Memories\MemoryOrigin;
use App\Domain\People\Merge\UnmergedPerson;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Risk\GrantedAreas;

/*
 * Šev 1 (#1113, D3a): zakázka, kontaktní osoba, paměť ani soubor se na sloučeného člověka nově
 * nezapíšou. Odmítnutí `person_merged` nese výsledného člověka a nic nevznikne.
 */

/** @return array{0: Company, 1: string, 2: string, 3: string} firma, sloučený, výsledný a zakázka jiného zákazníka */
function referencesMerged(): array
{
    $company = Companies::create('Hájek podlahy');
    $into = People::create($company, 'Jana Horáková', '+420777000111');
    $from = People::create($company, 'Jana H.', '+420777000222');
    $job = Jobs::create($company, People::create($company, 'Petr Malý', '+420777000333'), 'Kuchyň Malý');
    People::merge($company, $from, $into);

    return [$company, $from, $into, $job];
}

/** Kolik je zakázek, kontaktů, pamětí a souborů: odmítnutý zápis nic nepřidá. */
function referencesCounts(Company $company): array
{
    return array_map(fn (string $table) => CompanyActions::count($company, $table), ['jobs', 'job_contacts', 'memories', 'files', 'file_objects']);
}

it('odkaz na sloučeného se odmítne jako sloučený a nic nevznikne', function (Closure $action) {
    FileFixtures::bindRetention();
    [$company, $from, $into, $job] = referencesMerged();
    $before = referencesCounts($company);

    $result = CompanyActions::run($company, $action(strtoupper($from), $job));

    expect($result->rejectionCode(''))->toBe(UnmergedPerson::MERGED)
        ->and($result->data['person_id'])->toBe($into)
        ->and(referencesCounts($company))->toBe($before);
})->with([
    'zakázka' => [fn (string $person) => new CreateJob($person, 'Koupelna')],
    // Člověk se zamyká před místností tahu, proto odmítnutí dřív, než se místnost hledá.
    'poptávka z rozhovoru' => [fn (string $person) => new OpenEnquiry($person, 'Koupelna', JobSources::MANUAL, (string) Str::uuid7(), (string) Str::uuid7())],
    'kontaktní osoba' => [fn (string $person, string $job) => new AddJobContact($job, $person)],
    'odebrání kontaktu' => [fn (string $person, string $job) => new RemoveJobContact($job, $person)],
    'paměť o člověku' => [fn (string $person) => new RememberMemory('person', $person, MemoryKind::Fact->value, 'Má psa.', MemoryOrigin::Said->value)],
    'soubor o člověku' => [fn (string $person) => new ReserveFile(str_repeat('a', 64), 'image/png', 10, 'person', $person, 'communication', Origin::System)],
]);

it('Bára v rozsahu výsledného projde stropem i povolením oblasti se starým ID, a odmítne ji až stráž', function (Closure $action) {
    FileFixtures::bindRetention();
    [$company, $from, $into] = referencesMerged();
    // Povolení jen pro výsledného: zákazník akce se sloučeným vede na něj (`PersonCustomer`).
    GrantedAreas::install(true, onlyFor: $into);
    $member = Companies::user();
    Companies::addMember($company, $member);
    $assistant = Actor::assistantFor($company->id, $member->id)->under(VerdictCeiling::gate(Verdict::ExecuteAndNotify, $into, true));
    $before = referencesCounts($company);

    $result = CompanyActions::run($company, $action($from), actor: $assistant);

    expect($result->rejectionCode(''))->toBe(UnmergedPerson::MERGED)
        ->and(referencesCounts($company))->toBe($before);
})->with([
    'zakázka' => [fn (string $person) => new CreateJob($person, 'Koupelna')],
    'poptávka z rozhovoru' => [fn (string $person) => new OpenEnquiry($person, 'Koupelna', JobSources::MANUAL, (string) Str::uuid7(), (string) Str::uuid7())],
    'soubor o člověku' => [fn (string $person) => new ReserveFile(str_repeat('a', 64), 'image/png', 10, 'person', $person, 'communication', Origin::System)],
]);

it('výsledný člověk odkaz přijme a soubor sloučeného má za zákazníka výsledného', function () {
    [$company, $from, $into, $job] = referencesMerged();

    expect(CompanyActions::run($company, new AddJobContact($job, $into))->ok())->toBeTrue()
        ->and(CompanyActions::run($company, new CreateJob($into, 'Koupelna'))->ok())->toBeTrue()
        ->and(CompanyContext::run($company->id, fn () => FileCustomer::ofSubject('person', $from)))->toBe($into);
});
