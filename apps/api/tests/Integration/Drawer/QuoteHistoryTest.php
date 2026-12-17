<?php

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Actions\WithdrawQuote;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Quotes;

/*
 * Druh `quotes` (#1535): detail nese všechny verze (číslo, částka, odesláno, přijato) a příběh z událostí `Quote*`;
 * výpis jde zúžit obdobím vzniku nabídky. Nabídka má tři verze: první odeslaná a přijatá, druhá odeslaná, třetí koncept.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    test()->travelTo(Appointments::at('2026-11-20 10:00'));
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Companies::user();
    Companies::addMember($this->company, $this->owner);
    $this->asOwner = Actor::assistantFor($this->company->id, $this->owner->id);
    $this->in = fn (Closure $read) => CompanyContext::run($this->company->id, fn () => $read(app(RecordKinds::class)));
    $this->read = fn (string $id): ?array => ($this->in)(fn (RecordKinds $kinds) => $kinds->read("quotes/{$id}", $this->asOwner));
    $this->list = fn (array $filters): RecordPage => ($this->in)(fn (RecordKinds $kinds) => $kinds->list($kinds->query('quotes', $filters), $this->asOwner));
});

it('detail ukáže všechny verze s číslem, částkou, odesláním a tou, kterou zákazník přijal', function () {
    $quote = Quotes::create($this->company);
    expect(Quotes::run($this->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    test()->travel(2)->days();
    expect(CompanyActions::run($this->company, new EditQuote($quote, 2, Quotes::content('Nový vinyl')))->ok())->toBeTrue();
    // Zákazník přijal verzi 1, nad ní leží neodeslaná verze 2.
    Quotes::setState($this->company, $quote, 'accepted');

    $revisions = ($this->read)($quote)['revisions'];

    expect(array_map(fn (array $revision) => [$revision['revision_no'], $revision['payable'], $revision['sent_at'], $revision['accepted']], $revisions))->toBe([
        [1, '7 000 Kč', '2026-11-20T10:00:00+01:00', true],
        [2, '7 000 Kč', null, false],
    ])
        ->and($revisions[0]['app'])->toBe(['payable_hellers' => 700000, 'currency' => 'CZK']);
});

it('příběh jde od nejstaršího kroku s časem a číslem verze, bez částek a důvodů', function () {
    $quote = Quotes::create($this->company);
    test()->travel(1)->hours();
    expect(Quotes::run($this->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    test()->travel(1)->hours();
    expect(CompanyActions::run($this->company, new EditQuote($quote, 2, Quotes::content('Nový vinyl')))->ok())->toBeTrue();
    test()->travel(1)->hours();
    expect(Quotes::run($this->company, SendQuote::direct($quote, 3))->ok())->toBeTrue();
    test()->travel(1)->hours();
    expect(Quotes::run($this->company, new WithdrawQuote($quote, 4))->ok())->toBeTrue();

    $story = ($this->read)($quote)['story'];

    // Čas události je čas transakce z databáze, ne z hodin testu: ověřuje se pořadí a tvar, ne hodnota.
    expect(array_map(fn (array $step) => [$step['kind'], $step['revision_no']], $story))->toBe([['created', 1], ['sent', 1], ['edited', 2], ['sent', 2], ['withdrawn', 2]])
        ->and(array_column($story, 'at'))->each->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/')
        ->and(array_column($story, 'at'))->toBe(collect(array_column($story, 'at'))->sort()->values()->all());
});

it('výpis jde zúžit obdobím vzniku nabídky, oba dny včetně', function () {
    $october = Quotes::create($this->company, '777111111');
    $november = Quotes::create($this->company, '777222222');
    CompanyActions::run($this->company, new RunStatement("update quotes set created_at = '2026-10-15 10:00:00+00' where id = ?", [$october]));
    $ids = fn (array $filters) => array_map(fn (RecordRow $row) => $row->address->id, ($this->list)($filters)->items);

    expect($ids(['from' => '2026-10-01', 'to' => '2026-10-15']))->toBe([$october])
        ->and($ids(['from' => '2026-10-16']))->toBe([$november])
        ->and($ids(['to' => '2026-10-14']))->toBe([])
        ->and($ids([]))->toBe([$november, $october]);
});
