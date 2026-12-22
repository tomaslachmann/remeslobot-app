<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\Quotes\Actions\AcceptQuote;
use App\Domain\Quotes\Actions\DeclineQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Actions\WithdrawQuote;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Quotes;
use Tests\Support\Rules;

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
        ->and($revisions[0]['app'])->toBe(['payable_hellers' => 700000, 'currency' => 'CZK', 'pdf_revision_id' => null]);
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

/** Zákazník přes odkaz zakázky nabídky odpoví na verzi 1 (přijme / odmítne); vrátí zakázku. */
function answeredQuote(object $test, string $phone, Closure $answer): string
{
    $quote = Quotes::create($test->company, $phone);
    expect(Quotes::run($test->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    $job = Quotes::load($test->company, $quote)->job_id;
    $links = app(PortalLinks::class);
    $token = $links->issue(Rules::tradesman($test->company), $job, Jobs::load($test->company, $job)->customer_person_id);
    $customer = CompanyContext::run($test->company->id, fn () => $links->actor($links->open($token) ?? throw new LogicException('Odkaz neplatí.')));
    expect(app(Actions::class)->run($customer, $answer($quote, Quotes::revision($test->company, $quote)->id))->ok())->toBeTrue();

    return $quote;
}

it('příběh má krok přijetí zákazníkem a odmítnutí zákazníkem, u odmítnutí s důvodem jen v detailu jako slova zákazníka', function () {
    $accepted = answeredQuote($this, '777111111', fn (string $quote, string $revision) => new AcceptQuote($quote, $revision, 2));
    $declined = answeredQuote($this, '777222222', fn (string $quote, string $revision) => new DeclineQuote($quote, $revision, 'Moc drahé.', 2));

    $rows = array_column(($this->list)([])->toArray()['items'], 'document', 'address');
    expect($rows["quotes/{$accepted}"]['accepted_at'])->toBe(($this->read)($accepted)['story'][2]['at'])
        ->and($rows["quotes/{$accepted}"])->not->toHaveKey('declined_at')
        ->and($rows["quotes/{$declined}"]['declined_at'])->toBe(($this->read)($declined)['story'][2]['at'])
        ->and($rows["quotes/{$declined}"])->not->toHaveKey('accepted_at');

    // Vytvoření a odeslání jdou v testech akcí bez uživatele (aktér systém); rozhoduje poslední krok.
    $steps = fn (string $id) => array_slice(array_map(fn (array $step) => [$step['kind'], $step['by']], ($this->read)($id)['story']), 2);

    expect($steps($accepted))->toBe([['accepted', 'customer']])
        ->and($steps($declined))->toBe([['declined', 'customer']])
        ->and(($this->read)($declined)['decline_customer_words'])->toBe('Moc drahé.')
        ->and(json_encode(($this->read)($declined)['story']))->not->toContain('drahé')
        ->and(($this->read)($accepted)['revisions'][0]['accepted'])->toBeTrue();
});

it('odmítnutí při ztrátě zakázky je v příběhu od řemeslníka, ne od zákazníka', function () {
    $quote = Quotes::create($this->company);
    expect(Quotes::run($this->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    $job = Quotes::load($this->company, $quote)->job_id;
    $tradesman = Rules::tradesman($this->company);
    expect(Jobs::run($this->company, new AdvanceJobStatus($job, JobStatus::Lost, CloseReason::Price), actor: $tradesman)->ok())->toBeTrue();

    expect(array_slice(array_map(fn (array $step) => [$step['kind'], $step['by']], ($this->read)($quote)['story']), 2))->toBe([['declined', 'tradesman']]);
});

it('verze bez částky ve snímku má payable null a koncept sent_at null', function () {
    $quote = Quotes::create($this->company);
    CompanyActions::run($this->company, new RunStatement("update quote_revisions set totals = '{}' where quote_id = ?", [$quote]));

    expect(($this->read)($quote)['revisions'])->toBe([['revision_no' => 1, 'payable' => null, 'sent_at' => null, 'accepted' => false, 'app' => ['payable_hellers' => null, 'currency' => 'CZK', 'pdf_revision_id' => null]]]);
});

it('model dostane verze bez bloku app: žádné haléře ani měna', function () {
    $quote = Quotes::create($this->company);
    expect(Quotes::run($this->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();

    $forModel = ($this->in)(fn (RecordKinds $kinds) => $kinds->readForModel("quotes/{$quote}", $this->asOwner));

    expect($forModel['revisions'])->toBe([['revision_no' => 1, 'payable' => '7 000 Kč', 'sent_at' => '2026-11-20T10:00:00+01:00', 'accepted' => false]])
        ->and(json_encode($forModel))->not->toContain('hellers')->not->toContain('"app"');
});

it('cizí firma, zákazník a odkaz zákazníka detail ani verze nenačtou', function () {
    $quote = Quotes::create($this->company);
    $other = Companies::create('Novák instalace');
    Companies::addMember($other, $this->owner);
    $person = Quotes::load($this->company, $quote)->job_id;
    $customer = Actor::customerLink($this->company->id, Jobs::load($this->company, $person)->customer_person_id);

    expect(fn () => ($this->in)(fn (RecordKinds $kinds) => $kinds->read("quotes/{$quote}", $customer)))->toThrow(Rejection::class, 'Záznamy druhu quotes vidí jen vlastník firmy')
        ->and(fn () => ($this->in)(fn (RecordKinds $kinds) => $kinds->readForModel("quotes/{$quote}", $customer)))->toThrow(Rejection::class)
        ->and(CompanyContext::run($other->id, fn () => app(RecordKinds::class)->read("quotes/{$quote}", Actor::assistantFor($other->id, $this->owner->id))))->toBeNull();
});

it('odmítnutí patří jen odeslané verzi, nová úprava ho skryje až odesláním', function () {
    $quote = answeredQuote($this, '777111111', fn ($id, $revision) => new DeclineQuote($id, $revision, null, 2));
    $row = fn () => ($this->list)([])->items[0]->toArray()['document'];
    expect(CompanyActions::run($this->company, new EditQuote($quote, 3, Quotes::content()))->ok())->toBeTrue();
    expect($row())->toMatchArray(['revision_no' => 1, 'declined_at' => ($this->read)($quote)['story'][2]['at']]);
    expect(Quotes::run($this->company, SendQuote::direct($quote, 4))->ok())->toBeTrue();
    expect($row()['revision_no'])->toBe(2)->and($row())->not->toHaveKey('declined_at');
});
