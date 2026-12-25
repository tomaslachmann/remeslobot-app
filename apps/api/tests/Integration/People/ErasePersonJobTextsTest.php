<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\HandoverProtocols\Actions\DraftHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\EditHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\SignHandoverProtocol;
use App\Domain\HandoverProtocols\Content\HandoverContent;
use App\Domain\HandoverProtocols\Signing\HandoverSignatureRetention;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Merge\UnmergedPerson;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Šev 1 (#1569, díl „texty u zakázky“): kroky výmazu Zápisníku, nákladů, předávacích protokolů a odkazů do portálu
 * přes `ErasePerson` a stráž zápisu textu k zakázce vymazaného zákazníka.
 *
 * | Data nebo zápis | Po výmazu zákazníka |
 * |---|---|
 * | záznam Zápisníku u jeho zakázky, i u zakázky sloučeného | smazaný |
 * | popis nákladu u jeho zakázky, i zrušeného | smazaný; náklad s částkou a zakázkou zůstane |
 * | nepodepsaný předávací protokol jeho zakázky | zahozený i s vazbami na fotky |
 * | podepsaný předávací protokol | beze změny (doklad) |
 * | nepodepsaný protokol zakázky přepsané na jiného zákazníka: text naposled z doby vymazaného / jiného zákazníka | zahozený / beze změny (#1570) |
 * | odkaz do portálu, který dostal on nebo do něj sloučený (na zakázku i jen na člověka), a odkazy na jeho zakázku | odvolané |
 * | záznam, náklad, protokol a odkaz jiného zákazníka, záznam a náklad bez zakázky, jiná firma | beze změny |
 * | nový záznam, náklad s popisem, popis nákladu, přeřazení nákladu s popisem, nový protokol | `person_erased` |
 * | oprava částky nákladu, náklad jiného zákazníka | projde |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class]);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    [$this->company, $this->other] = Companies::two();
    $this->actors = [];
    foreach ([$this->company, $this->other] as $company) {
        $member = Companies::user();
        Companies::addMember($company, $member);
        $this->actors[$company->id] = Actor::tradesman($company->id, (string) $member->id);
    }
    $this->run = fn (Action $action, ?Company $company = null): Result => CompanyActions::run($company ?? $this->company, $action, actor: $this->actors[($company ?? $this->company)->id]);
    $this->ok = function (Action $action, ?Company $company = null): array {
        $result = ($this->run)($action, $company);
        expect($result->ok())->toBeTrue($action::class.': '.($result->reason ?? ''));

        return $result->data;
    };
    $this->note = fn (?string $job, string $text, ?Company $company = null): string => ($this->ok)(new AddNotebookEntry('Nákup', $text, null, null, $job, 'conversation'), $company)['entry_id'];
    $this->cost = fn (?string $job, string $description, ?Company $company = null): string => ($this->ok)(new RecordCost(CostOrigin::Spoken, null, $job, null, null, 50000, 'CZK', null, [], description: $description), $company)['cost_id'];
    $this->draft = fn (string $job, array $photos = [], ?Company $company = null): string => ($this->ok)(new DraftHandoverProtocol($job, new HandoverContent('Koupelna paní Horákové.', 'Horáková chce dodělat spáru.', $photos)), $company)['protocol_id'];
    $this->token = fn (string $job, string $person, ?Company $company = null): string => app(PortalLinks::class)->issue($this->actors[($company ?? $this->company)->id], $job, $person);
    $this->rows = fn (string $table, ?Company $company = null): array => CompanyContext::run(($company ?? $this->company)->id, fn () => DB::table($table)->orderBy('id')->get()->map(fn (object $row) => (array) $row)->keyBy('id')->all());
    $this->erase = fn (string $person) => ($this->ok)(new ErasePerson($person));

    $this->erased = People::create($this->company, 'Jana Horáková', '+420777000111');
    $this->job = Jobs::create($this->company, $this->erased, 'Koupelna Horáková');
    $this->neighbour = People::create($this->company, 'Petr Soused', '+420777000222');
    $this->neighbourJob = Jobs::create($this->company, $this->neighbour, 'Plot');
});

it('záznamy Zápisníku u zakázek vymazaného i sloučeného zmizí, ostatní zůstanou', function () {
    $merged = People::create($this->company, 'J. Horáková', '+420777000333');
    $mergedJob = Jobs::create($this->company, $merged, 'Kuchyň Horáková');
    $gone = [($this->note)($this->job, 'lepidlo pro Horákovou'), ($this->note)($mergedJob, 'dřez k Horákové')];
    $kept = [($this->note)(null, 'silikon'), ($this->note)($this->neighbourJob, 'pletivo')];
    $foreign = ($this->note)(null, 'lepidlo pro Horákovou', $this->other);
    People::merge($this->company, $merged, $this->erased);

    ($this->erase)($this->erased);

    expect(array_keys(($this->rows)('notebook_entries')))->toEqualCanonicalizing($kept)
        ->and(array_intersect($gone, array_keys(($this->rows)('notebook_entries'))))->toBe([])
        ->and(array_keys(($this->rows)('notebook_entries', $this->other)))->toBe([$foreign]);
});

it('nákladům u zakázek vymazaného zmizí popis, částka a zakázka zůstanou; režie a cizí náklad se nemění', function () {
    $cost = ($this->cost)($this->job, 'cesta k Horákové');
    $cancelled = ($this->cost)($this->job, 'lepidlo pro Horákovou');
    ($this->ok)(new CancelCost($cancelled));
    $kept = [($this->cost)(null, 'vrtačka'), ($this->cost)($this->neighbourJob, 'beton pro Souseda')];
    ($this->cost)(null, 'cesta k Horákové', $this->other);
    $before = ($this->rows)('costs');
    $foreign = ($this->rows)('costs', $this->other);

    ($this->erase)($this->erased);

    $after = ($this->rows)('costs');
    expect($after[$cost]['description'])->toBeNull()
        ->and($after[$cancelled])->toMatchArray(['description' => null, 'cancelled_at' => $before[$cancelled]['cancelled_at'], 'total' => 50000])
        ->and($after[$cost]['version'])->toBe($before[$cost]['version'] + 1)
        ->and(array_diff_key($after[$cost], ['description' => 1, 'version' => 1, 'updated_at' => 1]))->toBe(array_diff_key($before[$cost], ['description' => 1, 'version' => 1, 'updated_at' => 1]))
        ->and(array_intersect_key($after, array_flip($kept)))->toBe(array_intersect_key($before, array_flip($kept)))
        ->and(($this->rows)('costs', $this->other))->toBe($foreign);
});

it('nepodepsaný předávací protokol zakázky vymazaného se zahodí, podepsaný a protokol jiného zákazníka zůstanou', function () {
    $signed = ($this->draft)($this->job);
    $signature = app(Files::class)->storeTrusted(Actor::system($this->company->id), FileFixtures::stream(FileFixtures::png('podpis')), 'job', $this->job, HandoverSignatureRetention::NAME);
    ($this->ok)(new SignHandoverProtocol($signed, 1, $signature));
    $photo = fn (string $job): string => app(Files::class)->storeTrusted(Actor::system($this->company->id), FileFixtures::stream(FileFixtures::png($job)), 'job', $job, 'communication');
    $unsigned = ($this->draft)($this->job, [$photo($this->job)]);
    $kept = ($this->ok)(new DraftHandoverProtocol($this->neighbourJob, new HandoverContent('Plot ze dvou stran.', null, [$photo($this->neighbourJob)])))['protocol_id'];
    $foreignJob = Jobs::create($this->other, People::create($this->other, 'Jana Horáková', '+420777000111'), 'Koupelna Horáková');
    ($this->draft)($foreignJob, [], $this->other);
    $before = ($this->rows)('handover_protocols');
    $foreign = ($this->rows)('handover_protocols', $this->other);

    ($this->erase)($this->erased);

    $after = ($this->rows)('handover_protocols');
    expect(array_column(($this->rows)('handover_protocol_photos'), 'protocol_id'))->toBe([$kept])
        ->and(($this->rows)('handover_protocols', $this->other))->toBe($foreign)->toHaveCount(1);
    expect(array_keys($after))->toEqualCanonicalizing([$signed, $kept])
        ->and($after[$signed])->toBe($before[$signed])
        ->and($after[$signed]['work'])->toBe('Koupelna paní Horákové.')
        ->and($after[$kept])->toBe($before[$kept])
        ->and($before)->toHaveKey($unsigned)
        ->and(CompanyActions::events($this->company, 'handover_protocol.discarded'))->toHaveCount(1);
});

it('nepodepsaný protokol zakázky přepsané na jiného zákazníka se zahodí, když jeho text naposled vznikl v době vymazaného', function () {
    $move = fn (string $job, string $customer) => ($this->ok)(new ChangeJobCustomer($job, $customer, Jobs::load($this->company, $job)->version));
    $photo = fn (string $job): string => app(Files::class)->storeTrusted(Actor::system($this->company->id), FileFixtures::stream(FileFixtures::png($job)), 'job', $job, 'communication');
    $jobs = array_map(fn (string $title): string => Jobs::create($this->company, $title === 'Vrata' ? $this->neighbour : $this->erased, $title), ['Koupelna', 'Kuchyň', 'Terasa', 'Vrata']);
    [, $photosOnly, , $returned] = $jobs;
    $drafts = array_map(fn (string $job): string => ($this->draft)($job), $jobs);
    // Předchozímu zákazníkovi se zakázka vrátí; pro vymazaného se u protokolu změnily jen fotky.
    $move($returned, $this->erased);
    ($this->ok)(new EditHandoverProtocol($drafts[3], 1, photoFileIds: [$photo($returned)]));
    array_map(fn (string $job) => $move($job, $this->neighbour), $jobs);
    ($this->ok)(new EditHandoverProtocol($drafts[1], 1, photoFileIds: [$photo($photosOnly)]));
    ($this->ok)(new EditHandoverProtocol($drafts[2], 1, work: 'Terasa pana Souseda.'));
    $foreignDraft = ($this->draft)($this->neighbourJob);
    $before = ($this->rows)('handover_protocols');

    ($this->erase)($this->erased);

    $kept = [$drafts[2], $drafts[3], $foreignDraft];
    expect(($this->rows)('handover_protocols'))->toEqual(array_intersect_key($before, array_flip($kept)))
        ->and(CompanyActions::events($this->company, 'handover_protocol.discarded'))->toHaveCount(2);
});

it('odkazy do portálu, které vymazaný dostal, a odkazy na jeho zakázku přestanou platit; cizí platí dál', function () {
    ($this->ok)(new AddJobContact($this->neighbourJob, $this->erased));
    ($this->ok)(new AddJobContact($this->job, $this->neighbour));
    $merged = People::create($this->company, 'J. Horáková', '+420777000333');
    $mergedJob = Jobs::create($this->company, $merged, 'Kuchyň Horáková');
    $revoked = [
        'zákazník na své zakázce' => ($this->token)($this->job, $this->erased),
        'kontaktní osoba na cizí zakázce' => ($this->token)($this->neighbourJob, $this->erased),
        'cizí kontaktní osoba na jeho zakázce' => ($this->token)($this->job, $this->neighbour),
        'sloučený na své zakázce' => ($this->token)($mergedJob, $merged),
    ];
    $links = app(PortalLinks::class);
    $own = $links->issueLinked($this->actors[$this->company->id], null, $this->erased, 'odkaz-na-cloveka');
    $mergedOwn = $links->issueLinked($this->actors[$this->company->id], null, $merged, 'odkaz-na-slouceneho');
    People::merge($this->company, $merged, $this->erased);
    $valid = ($this->token)($this->neighbourJob, $this->neighbour);
    $foreignPerson = People::create($this->other, 'Jana Horáková', '+420777000111');
    $foreign = ($this->token)(Jobs::create($this->other, $foreignPerson, 'Koupelna Horáková'), $foreignPerson, $this->other);
    expect(array_map(fn (string $token) => $links->open($token) !== null, [...$revoked, 'cizí' => $valid]))->not->toContain(false);

    ($this->erase)($this->erased);

    expect(array_map(fn (string $token) => $links->open($token) === null, $revoked))->not->toContain(false)
        ->and($links->open($valid))->not->toBeNull()
        ->and($links->open($foreign))->not->toBeNull()
        ->and(array_column(($this->rows)('portal_links', $this->other), 'revoked_at'))->toBe([null])
        ->and(array_keys(array_filter(array_column(($this->rows)('portal_links'), 'revoked_at', 'id'), fn (?string $at) => $at === null)))->not->toContain($own, $mergedOwn)
        ->and(array_filter(array_column(($this->rows)('portal_links'), 'revoked_at')))->toHaveCount(6)
        ->and(CompanyActions::events($this->company, 'portal_link.revoked'))->toHaveCount(6);
});

it('text se k zakázce vymazaného nezapíše a nic se nezmění', function (Closure $action) {
    $cost = ($this->cost)($this->job, 'cesta k Horákové');
    $elsewhere = ($this->cost)($this->neighbourJob, 'beton pro Souseda');
    ($this->erase)($this->erased);
    $tables = ['notebook_entries', 'costs', 'handover_protocols'];
    $before = array_map($this->rows, $tables);

    $result = ($this->run)($action($this->job, $cost, $elsewhere));

    expect($result->rejectionCode(''))->toBe(UnmergedPerson::ERASED)
        ->and(array_map($this->rows, $tables))->toBe($before);
})->with([
    'záznam Zápisníku' => [fn (string $job) => new AddNotebookEntry('Nákup', 'lepidlo pro Horákovou', null, null, $job, 'conversation')],
    'náklad s popisem' => [fn (string $job) => new RecordCost(CostOrigin::Spoken, null, $job, null, null, 50000, 'CZK', null, [], description: 'cesta k Horákové')],
    'popis nákladu' => [fn (string $job, string $cost) => new CorrectCost($cost, 2, description: 'cesta k Horákové')],
    'přeřazení nákladu s popisem' => [fn (string $job, string $cost, string $elsewhere) => new CorrectCost($elsewhere, 1, jobId: $job)],
    'předávací protokol' => [fn (string $job) => new DraftHandoverProtocol($job, new HandoverContent('Koupelna paní Horákové.', null))],
]);

it('zakázku vymazaného jde dál vést bez textu a zápisy k jinému zákazníkovi projdou', function () {
    $cost = ($this->cost)($this->job, 'cesta k Horákové');
    ($this->erase)($this->erased);

    ($this->ok)(new CorrectCost($cost, 2, total: 60000));
    ($this->ok)(new CorrectCost($cost, 3, overhead: true));
    // Náklad bez popisu k zakázce vymazaného zapsat jde: stráž hlídá jen volný text.
    ($this->ok)(new CorrectCost($cost, 4, jobId: $this->job));
    ($this->note)($this->neighbourJob, 'pletivo');
    ($this->note)(null, 'silikon');
    ($this->cost)($this->neighbourJob, 'beton pro Souseda');
    ($this->draft)($this->neighbourJob);

    expect(($this->rows)('costs')[$cost])->toMatchArray(['total' => 60000, 'job_id' => $this->job, 'description' => null]);
});
