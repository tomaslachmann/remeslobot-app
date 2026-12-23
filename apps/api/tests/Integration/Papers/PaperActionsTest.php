<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\InvocationAuthors;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\DiscardPaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\Papers\Paper;
use App\Domain\Papers\Papers;
use App\Domain\Papers\PaperVersion;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Actions\SetPersonBillingDetails;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Dokument, jádro (#2285): operace přes šev 1 (`Actions::run`) a čtení přes `Papers`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | založení u zakázky nebo přímo na člověka | dokument s verzí 1, událost bez obsahu |
 * | obě vazby nebo žádná, vymazaný či sloučený člověk | odmítnuto, nic nevznikne |
 * | úprava | nová verze, stará beze změny, ponechaný blok drží ID |
 * | stejný obsah | nová verze nevznikne |
 * | stejný obsah, změněné údaje stran | nová verze |
 * | stará verze příkazu nebo souběžná úprava | konflikt, nic se nepřepíše |
 * | zahození | zmizí z výpisu, upravit ani znovu zahodit nejde, verze zůstanou |
 * | zákazník / cizí firma | odmítnuto / 404 |
 */

uses(CleanDatabase::class);

const PAPER_EDIT_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'paper_edit_test'");
    $result = app(App\Domain\Actions\Actions::class)->run(
        App\Domain\Actions\Actor::tradesman($argv[1], '0190a000-0000-7000-8000-000000000001'),
        new App\Domain\Papers\Actions\EditPaper($argv[2], 1, title: $argv[3]),
    );
    echo json_encode($result->outcome->value);
    PHP;

beforeEach(function () {
    $this->company = Companies::create('Hájek');
    $this->customer = People::create($this->company, 'Jana Nováková', '+420602555111');
    $this->job = Jobs::create($this->company, $this->customer);
    $member = Companies::user(['name' => 'Pavel Hájek']);
    Companies::addMember($this->company, $member);
    $this->tradesman = Actor::tradesman($this->company->id, (string) $member->id);
    $this->run = fn (Action $action, ?Actor $actor = null): Result => CompanyActions::run($this->company, $action, actor: $actor ?? $this->tradesman);
    $this->blocks = [
        ['type' => 'heading', 'slots' => ['text' => 'Záruka', 'level' => 1]],
        ['type' => 'paragraph', 'slots' => ['text' => 'Na práci je záruka 24 měsíců.']],
    ];
    $this->create = fn (?string $jobId = null, ?string $personId = null): string => CompanyActions::string(
        ($this->run)(new CreatePaper($jobId ?? ($personId === null ? $this->job : null), $personId, 'Záruční list', $this->blocks, ['company']))->data['paper_id'] ?? null,
        'Dokument nevznikl.',
    );
    $this->read = fn (Closure $read): mixed => CompanyContext::run($this->company->id, $read);
    $this->versions = fn (string $id): array => ($this->read)(fn () => Papers::find($id)->versions()->get()->all());
});

it('založí dokument u zakázky s první verzí, snímkem stran a autorem; událost nenese název ani obsah', function () {
    $result = ($this->run)(new CreatePaper($this->job, null, '  Záruční list ', $this->blocks, ['customer', 'company', 'customer']));

    $id = $result->data['paper_id'];
    $paper = ($this->read)(fn () => Papers::find($id));
    $version = ($this->read)(fn () => $paper->latestVersion());
    expect($result->data)->toMatchArray(['version' => 1, 'number' => 1])
        ->and($paper->only(['job_id', 'person_id', 'title', 'version', 'locked_at', 'signed_at', 'discarded_at']))->toBe([
            'job_id' => $this->job, 'person_id' => null, 'title' => 'Záruční list', 'version' => 1, 'locked_at' => null, 'signed_at' => null, 'discarded_at' => null,
        ])
        ->and(array_map(fn (array $block) => ['type' => $block['type'], 'slots' => $block['slots']], $version->content))->toEqual($this->blocks)
        ->and(array_filter(array_column($version->content, 'id'), Str::isUuid(...)))->toHaveCount(2)
        ->and($version->signers)->toBe(['company', 'customer'])
        ->and($version->parties['company']['name'])->toBe('Hájek')
        ->and($version->parties['customer'])->toMatchArray(['person_id' => $this->customer, 'name' => 'Jana Nováková'])
        ->and($version->fingerprint())->toBe($version->content_sha256)
        ->and(($this->read)(fn () => InvocationAuthors::users([$version->invocation_id])))->toBe([$version->invocation_id => $this->tradesman->id])
        ->and(CompanyActions::events($this->company, 'paper.'))->toEqual([
            ['type' => 'paper.created', 'aggregate_id' => $id, 'payload' => ['job_id' => $this->job, 'person_id' => null, 'number' => 1, 'block_count' => 2]],
        ]);
});

it('založí dokument přímo na člověka bez zakázky', function () {
    $id = ($this->create)(personId: $this->customer);

    expect(($this->read)(fn () => Papers::find($id))->only(['job_id', 'person_id']))->toBe(['job_id' => null, 'person_id' => $this->customer]);
});

it('dokument musí patřit právě jednomu', function (bool $job, bool $person) {
    $result = ($this->run)(new CreatePaper($job ? $this->job : null, $person ? $this->customer : null, 'Dopis', $this->blocks));

    expect($result->data['code'] ?? null)->toBe('owner_required')->and(CompanyActions::count($this->company, 'papers'))->toBe(0);
})->with(['oběma' => [true, true], 'nikomu' => [false, false]]);

it('k vymazanému člověku dokument nezaloží a jeho dosavadní už neexistuje', function (bool $onJob) {
    $id = $onJob ? ($this->create)() : ($this->create)(personId: $this->customer);
    ($this->run)(new ErasePerson($this->customer));

    $created = ($this->run)(new CreatePaper($onJob ? $this->job : null, $onJob ? null : $this->customer, 'Dopis', $this->blocks));

    expect($created->data['code'] ?? null)->toBe(UnmergedPerson::ERASED)
        ->and(fn () => ($this->run)(new EditPaper($id, 1, title: 'Jinak')))->toThrow(ModelNotFoundException::class)
        ->and(fn () => ($this->run)(new DiscardPaper($id, 1)))->toThrow(ModelNotFoundException::class);
})->with(['u zakázky' => [true], 'na člověku' => [false]]);

it('na sloučeného člověka dokument nezaloží', function () {
    $from = People::create($this->company, 'Jana N.', '+420602555999');
    People::merge($this->company, $from, $this->customer);

    expect(($this->run)(new CreatePaper(null, $from, 'Dopis', $this->blocks))->data['code'] ?? null)->toBe(UnmergedPerson::MERGED);
});

it('úprava založí další verzi, stará zůstane beze změny a ponechaný blok drží ID', function () {
    $id = ($this->create)();
    [$first] = ($this->versions)($id);
    $kept = $first->content[0];

    $result = ($this->run)(new EditPaper($id, 1, blocks: [$kept, ['type' => 'paragraph', 'slots' => ['text' => 'Záruka je 36 měsíců.']]]));

    [$old, $new] = ($this->versions)($id);
    expect($result->data)->toMatchArray(['paper_id' => $id, 'version' => 2, 'number' => 2, 'unchanged' => false])
        ->and($old->getAttributes())->toBe($first->getAttributes())
        ->and($new->title)->toBe('Záruční list')
        ->and($new->signers)->toBe(['company'])
        ->and($new->content[0])->toEqual($kept)
        ->and($new->content[1]['id'])->not->toBe($old->content[1]['id'])
        ->and($new->content[1]['slots']['text'])->toBe('Záruka je 36 měsíců.')
        ->and($new->content_sha256)->not->toBe($old->content_sha256)
        ->and(CompanyActions::events($this->company, 'paper.edited')[0]['payload'])->toEqual([
            'job_id' => $this->job, 'person_id' => null, 'number' => 2, 'fields' => ['blocks'], 'block_count' => 2,
        ]);
});

it('nový název je v dokumentu i v nové verzi, starší verze má původní', function () {
    $id = ($this->create)();

    ($this->run)(new EditPaper($id, 1, title: 'Záruka', signers: []));

    expect(($this->read)(fn () => Papers::find($id))->title)->toBe('Záruka')
        ->and(array_map(fn (PaperVersion $version) => [$version->title, $version->signers], ($this->versions)($id)))->toBe([['Záruční list', ['company']], ['Záruka', []]])
        ->and(CompanyActions::events($this->company, 'paper.edited')[0]['payload']['fields'])->toBe(['title', 'signers']);
});

it('stejný obsah není změna: verze ani událost nevznikne', function () {
    $id = ($this->create)();
    [$first] = ($this->versions)($id);

    $result = ($this->run)(new EditPaper($id, 1, ' Záruční list', $first->content, ['company']));

    expect($result->data)->toMatchArray(['unchanged' => true, 'version' => 1, 'number' => 1])
        ->and(($this->versions)($id))->toHaveCount(1)
        ->and(CompanyActions::events($this->company, 'paper.edited'))->toBe([]);
});

it('stejný obsah po změně fakturačních údajů nebo zákazníka zakázky založí verzi s novými stranami', function (Closure $change, array $customer) {
    $id = ($this->create)();
    [$first] = ($this->versions)($id);
    $change->call($this);

    $result = ($this->run)(new EditPaper($id, 1, blocks: $first->content));

    [$old, $new] = ($this->versions)($id);
    expect($result->data)->toMatchArray(['unchanged' => false, 'version' => 2, 'number' => 2])
        ->and($old->parties)->toEqual($first->parties)
        ->and($new->parties['customer'])->toMatchArray($customer)
        ->and($new->content)->toEqual($first->content)
        ->and($new->content_sha256)->not->toBe($old->content_sha256)
        ->and(CompanyActions::events($this->company, 'paper.edited')[0]['payload']['fields'])->toBe(['parties'])
        ->and(($this->run)(new EditPaper($id, 2, blocks: $first->content))->data['unchanged'] ?? null)->toBeTrue();
})->with([
    'fakturační údaje' => [function () {
        $version = People::load($this->company, $this->customer)['person']->version;
        People::run($this->company, SetPersonBillingDetails::withoutSignature($this->customer, 'Nováková s.r.o.', new BusinessAddress('Dlouhá', '5', 'Praha', '11000', 'CZ'), null, null, $version));
    }, ['name' => 'Nováková s.r.o.', 'address' => ['street' => 'Dlouhá', 'building_number' => '5', 'city' => 'Praha', 'postal_code' => '11000', 'country' => 'CZ']]],
    'zákazník zakázky' => [function () {
        $other = People::create($this->company, 'Petr Dvořák', '+420602555333');
        Jobs::run($this->company, new ChangeJobCustomer($this->job, $other, Jobs::load($this->company, $this->job)->version));
    }, ['name' => 'Petr Dvořák']],
]);

it('zákazník bez jména má ve snímku kontakt, kterým se ukazuje', function () {
    $unnamed = People::create($this->company, null, '+420602555444');
    $id = ($this->create)(personId: $unnamed);

    $shown = ($this->read)(fn () => Person::query()->findOrFail($unnamed)->shownName());
    expect($shown)->not->toBeNull()
        ->and(($this->versions)($id)[0]->parties['customer']['name'])->toBe($shown);
});

it('ze dvou úprav spuštěných naráz projde jedna, druhá skončí konfliktem', function () {
    $id = ($this->create)();
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];

    try {
        // Zámek dokumentu zastaví obě úpravy ve chvíli, kdy ještě obě viděly verzi 1.
        $owner->select('select id from papers where id = ? for update', [$id]);
        foreach (['První', 'Druhá'] as $title) {
            $processes[] = AppProcess::start(PAPER_EDIT_SCRIPT, [$this->company->id, $id, $title]);
        }
        AppProcess::waitUntilBlocked('paper_edit_test', 2, $processes);
    } finally {
        $owner->rollBack();
    }

    $outcomes = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
        $outcomes[] = json_decode($process->getOutput(), true);
    }
    expect($outcomes)->toEqualCanonicalizing([Outcome::Ok->value, Outcome::Conflict->value])
        ->and(($this->versions)($id))->toHaveCount(2)
        ->and(($this->read)(fn () => Papers::find($id))->version)->toBe(2)
        ->and(CompanyActions::events($this->company, 'paper.edited'))->toHaveCount(1);
});

it('úprava a zahození se starou verzí skončí konfliktem a nic nepřepíše, prázdná úprava se odmítne', function () {
    $id = ($this->create)();
    ($this->run)(new EditPaper($id, 1, title: 'Záruka'));

    expect(($this->run)(new EditPaper($id, 1, title: 'Pozdě'))->outcome)->toBe(Outcome::Conflict)
        ->and(($this->run)(new DiscardPaper($id, 1))->outcome)->toBe(Outcome::Conflict)
        ->and(($this->run)(new EditPaper($id, 2))->data['code'] ?? null)->toBe('nothing_to_edit')
        ->and(($this->read)(fn () => Papers::find($id))->only(['title', 'version', 'discarded_at']))->toBe(['title' => 'Záruka', 'version' => 2, 'discarded_at' => null])
        ->and(($this->versions)($id))->toHaveCount(2);
});

it('zahozený dokument nejde upravit ani znovu zahodit, z výpisu zmizí a verze zůstanou', function () {
    $id = ($this->create)();

    $result = ($this->run)(new DiscardPaper($id, 1));

    expect($result->data)->toEqual(['paper_id' => $id, 'version' => 2])
        ->and(($this->run)(new EditPaper($id, 2, title: 'Jinak'))->data['code'] ?? null)->toBe(Paper::DISCARDED)
        ->and(($this->run)(new DiscardPaper($id, 2))->data['code'] ?? null)->toBe(Paper::DISCARDED)
        ->and(($this->read)(fn () => Papers::ofJob($this->job))->all())->toBe([])
        ->and(($this->read)(fn () => Papers::find($id))->discarded_at)->not->toBeNull()
        ->and(($this->versions)($id))->toHaveCount(1)
        ->and(CompanyActions::events($this->company, 'paper.discarded'))->toEqual([
            ['type' => 'paper.discarded', 'aggregate_id' => $id, 'payload' => ['job_id' => $this->job, 'person_id' => null]],
        ]);
});

it('vypíše dokumenty zakázky a člověka od nejnovějšího, u člověka i ty z jeho zakázek a od sloučeného', function () {
    $other = People::create($this->company, 'Petr Dvořák', '+420602555333');
    $duplicate = People::create($this->company, 'Jana N.', '+420602555999');
    $onJob = ($this->create)();
    $onPerson = ($this->create)(personId: $this->customer);
    $onDuplicate = ($this->create)(personId: $duplicate);
    ($this->create)(personId: $other);
    People::merge($this->company, $duplicate, $this->customer);
    $ids = fn (Closure $read): array => ($this->read)(fn () => $read()->pluck('id')->all());

    expect($ids(fn () => Papers::ofJob($this->job)))->toBe([$onJob])
        ->and($ids(fn () => Papers::ofPerson($this->customer)))->toBe([$onDuplicate, $onPerson, $onJob])
        ->and($ids(fn () => Papers::ofPerson($duplicate)))->toBe([$onDuplicate, $onPerson, $onJob]);
});

it('Bára za řemeslníka dokument založí, upraví i zahodí rovnou, zákazník nic z toho', function () {
    $assistant = Actor::assistantFor($this->company->id, (string) $this->tradesman->id);
    $customer = Actor::customerLink($this->company->id, $this->customer);
    $new = new CreatePaper($this->job, null, 'Dopis', $this->blocks);

    expect(($this->run)($new, $customer)->ok())->toBeFalse()->and(CompanyActions::count($this->company, 'papers'))->toBe(0);
    $id = ($this->run)($new, $assistant)->data['paper_id'];
    expect(($this->run)(new EditPaper($id, 1, title: 'Zákazník'), $customer)->ok())->toBeFalse()
        ->and(($this->run)(new DiscardPaper($id, 1), $customer)->ok())->toBeFalse()
        ->and(($this->run)(new EditPaper($id, 1, title: 'Bára'), $assistant)->ok())->toBeTrue()
        ->and(($this->run)(new DiscardPaper($id, 2), $assistant)->ok())->toBeTrue();
});

it('cizí firma dokument, zakázku ani člověka nenajde', function () {
    $id = ($this->create)();
    $other = Companies::create('Novák');
    $asOther = fn (Action $action): Result => CompanyActions::run($other, $action, actor: Actor::tradesman($other->id, (string) Str::uuid7()));
    $readOther = fn (Closure $read): mixed => CompanyContext::run($other->id, $read);

    expect(fn () => $asOther(new CreatePaper($this->job, null, 'Dopis', $this->blocks)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $asOther(new CreatePaper(null, $this->customer, 'Dopis', $this->blocks)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $asOther(new EditPaper($id, 1, title: 'Cizí')))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $asOther(new DiscardPaper($id, 1)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $readOther(fn () => Papers::find($id)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $readOther(fn () => Papers::ofJob($this->job)))->toThrow(ModelNotFoundException::class)
        ->and($readOther(fn () => Papers::ofPerson($this->customer))->all())->toBe([]);
});
