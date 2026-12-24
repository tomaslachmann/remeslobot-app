<?php

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\DiscardPaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\Papers\Paper;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Druh záznamu `papers` (#2286): písemnosti firmy pro čtecí nástroje šuplíku. Najdou se podle názvu, zakázky a zákazníka,
 * i když dokument patří zakázce; detail nese poslední verzi s bloky; zahozené a cizí se nečtou.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->company = Companies::create('Hájek podlahy');
    $owner = Companies::user();
    Companies::addMember($this->company, $owner);
    $this->writer = Actor::tradesman($this->company->id, $owner->id);
    $this->reader = Actor::assistantFor($this->company->id, $owner->id);
    $this->novak = People::create($this->company, 'Jan Novák', '+420777000001');
    $this->dvorak = People::create($this->company, 'Petr Dvořák', '+420777000002');
    $this->job = Jobs::create($this->company, $this->novak, 'Koupelna Vinohrady');
    $this->blocks = [['type' => 'paragraph', 'slots' => ['text' => 'Na práci je záruka 24 měsíců.']]];
    $add = function (string $day, string $title, ?string $job, ?string $person): string {
        $this->travelTo(CarbonImmutable::parse("{$day} 10:00"));

        return CompanyActions::run($this->company, new CreatePaper($job, $person, $title, $this->blocks, ['customer']), actor: $this->writer)->data['paper_id'];
    };
    $this->warranty = $add('2026-12-01', 'Záruční list', $this->job, null);
    $this->letter = $add('2026-12-05', 'Dopis o termínu', null, $this->novak);
    $this->contract = $add('2026-12-10', 'Smlouva o dílo', null, $this->dvorak);
    $this->thrown = $add('2026-12-11', 'Smlouva nanečisto', null, $this->dvorak);
    CompanyActions::run($this->company, new DiscardPaper($this->thrown, 1), actor: $this->writer);

    $this->in = fn (Closure $read) => CompanyContext::run($this->company->id, fn () => $read(app(RecordKinds::class)));
    $this->list = fn (array $filters = []): RecordPage => ($this->in)(fn (RecordKinds $kinds) => $kinds->list($kinds->query('papers', $filters), $this->reader));
    $this->search = fn (string $text, array $filters = []): RecordPage => ($this->in)(fn (RecordKinds $kinds) => $kinds->search(new TextQuery($text), $kinds->query('papers', $filters), $this->reader));
    $this->ids = fn (RecordPage $page): array => array_map(fn (RecordRow $row) => $row->address->id, $page->items);
});

it('výpis jde od nejnovějšího bez zahozených; řádek nese název, zákazníka, zakázku a stav', function () {
    $listed = ($this->list)();

    expect(($this->ids)($listed))->toBe([$this->contract, $this->letter, $this->warranty])
        ->and($listed->count)->toBe(3)
        ->and(array_map(fn (RecordRow $row) => [$row->title, $row->subtitle, $row->status], $listed->items))->toBe([
            ['Smlouva o dílo', 'Petr Dvořák', Paper::DRAFT],
            ['Dopis o termínu', 'Jan Novák', Paper::DRAFT],
            ['Záruční list', 'Jan Novák · Koupelna Vinohrady', Paper::DRAFT],
        ]);
});

it('řádek pro aplikaci nese, kde dokument je: u zakázky, jinak u člověka; model to nedostane', function () {
    $found = ($this->search)('Novák')->items;

    expect(array_map(fn (RecordRow $row) => $row->toArray()['home'] ?? null, $found))->toBe(["people/{$this->novak}", "jobs/{$this->job}"])
        ->and(array_filter($found, fn (RecordRow $row) => array_key_exists('home', $row->forModel())))->toBe([]);
});

it('filtry: člověk i s dokumenty svých zakázek, zakázka a den vzniku', function () {
    expect(($this->ids)(($this->list)(['person_id' => $this->novak])))->toBe([$this->letter, $this->warranty])
        ->and(($this->ids)(($this->list)(['job_id' => $this->job])))->toBe([$this->warranty])
        ->and(($this->ids)(($this->list)(['from' => '2026-12-05', 'to' => '2026-12-05'])))->toBe([$this->letter]);
});

it('hledání najde dokument podle názvu, zakázky i jména zákazníka, zahozený ne', function () {
    expect(($this->ids)(($this->search)('smlouva')))->toBe([$this->contract])
        ->and(($this->ids)(($this->search)('Vinohrady')))->toBe([$this->warranty])
        ->and(($this->ids)(($this->search)('Novák')))->toBe([$this->letter, $this->warranty])
        ->and(($this->ids)(($this->search)('Novák', ['job_id' => $this->job])))->toBe([$this->warranty]);
});

it('detail nese poslední verzi s bloky, stav, zakázku a zákazníka; zahozený se nepřečte', function () {
    CompanyActions::run($this->company, new EditPaper($this->warranty, 1, title: 'Záruka na obklad'), actor: $this->writer);
    $read = fn (string $id): ?array => ($this->in)(fn (RecordKinds $kinds) => $kinds->readForModel("papers/{$id}", $this->reader));

    $record = $read($this->warranty);
    expect($record)->toMatchArray([
        'address' => "papers/{$this->warranty}", 'title' => 'Záruka na obklad', 'state' => Paper::DRAFT, 'version' => 2, 'signers' => ['customer'],
        'job' => "jobs/{$this->job}", 'job_title' => 'Koupelna Vinohrady', 'customer' => "people/{$this->novak}", 'customer_name' => 'Jan Novák',
    ])
        ->and($record['blocks'])->toHaveCount(1)
        ->and($record['blocks'][0])->toHaveKeys(['id', 'type', 'slots'])
        ->and($read($this->thrown))->toBeNull();
});

it('stav říká, jestli dokument už někdo podepsal', function () {
    $papers = fn () => DB::connection(Connections::OWNER)->table('papers')->where('id', $this->letter);
    $status = fn (): ?string => ($this->in)(fn (RecordKinds $kinds) => $kinds->row("papers/{$this->letter}", $this->reader))?->status;

    $papers()->update(['locked_at' => now()]);
    expect($status())->toBe(Paper::PARTLY_SIGNED);
    $papers()->update(['signed_at' => now()]);
    expect($status())->toBe(Paper::SIGNED);
});

it('firma B dokumenty firmy A nevidí ani v hledání, ani ve čtení', function () {
    $b = Companies::create('Novák instalace');
    $user = Companies::user();
    Companies::addMember($b, $user);
    $reader = Actor::assistantFor($b->id, $user->id);
    $in = fn (Closure $read) => CompanyContext::run($b->id, fn () => $read(app(RecordKinds::class)));

    expect($in(fn (RecordKinds $kinds) => $kinds->list($kinds->query('papers'), $reader))->count)->toBe(0)
        ->and($in(fn (RecordKinds $kinds) => $kinds->search(new TextQuery('smlouva'), $kinds->query('papers'), $reader))->items)->toBe([])
        ->and($in(fn (RecordKinds $kinds) => $kinds->read("papers/{$this->contract}", $reader)))->toBeNull();
});

it('aplikace čte dokumenty zakázky a člověka přes výpis šuplíku; cizí firma u stejných ID nedostane nic', function () {
    ['token' => $token, 'company' => $companyId, 'user' => $user] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $person = People::create($company, 'Jana Horáková', '+420777000003');
    $job = Jobs::create($company, $person, 'Podlaha');
    $paper = CompanyActions::run($company, new CreatePaper($job, null, 'Protokol o prohlídce', $this->blocks, ['customer']), actor: Actor::tradesman($companyId, $user->id))->data['paper_id'];
    $read = fn (string $filter, string $id) => $this->withToken($token)->getJson("/api/companies/{$companyId}/drawer/records?kind=papers&filters[{$filter}]={$id}");

    foreach ([['job_id', $job], ['person_id', $person]] as [$filter, $id]) {
        $response = $read($filter, $id)->assertOk()->assertJsonPath('count', 1)
            ->assertJsonPath('items.0.address', "papers/{$paper}")->assertJsonPath('items.0.status', Paper::DRAFT)
            ->assertJsonPath('items.0.home', "jobs/{$job}");
        ApiContract::matches($response, 'GET', '/companies/{company}/drawer/records');
    }
    $read('job_id', $this->job)->assertOk()->assertJsonPath('items', []);
    $read('person_id', $this->novak)->assertOk()->assertJsonPath('items', []);
    $this->withToken($token)->getJson("/api/companies/{$this->company->id}/drawer/records?kind=papers")->assertNotFound();
});
