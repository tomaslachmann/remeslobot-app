<?php

use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Page\PortalPage;
use App\Domain\CustomerPortal\Page\PortalQuote;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Actions\WithdrawQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\CustomerPortal\PortalForms;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;
use Tests\Support\Rules;

/*
 * Nabídka v portálu (#274, část C): stránka ukáže poslední odeslanou verzi ze snímku (položky, částku s větou
 * o dani, platnost, stav) a „Přijímám“ přijme verzi, kterou stránka ukázala (`AcceptQuote`). Přijetí je jeden krok
 * bez jednorázového kódu (rozhodnutí zakladatele 4. 12. 2026, ADR 0005): stačí osobní odkaz.
 */

beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Europe/Prague')));

/** Odeslaná nabídka u nové zakázky; vrací firmu, nabídku, zakázku a jejího zákazníka. */
function portalQuoteScene(): array
{
    $company = Companies::create('Hájek podlahy');
    $id = Quotes::create($company);
    expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue();
    $job = Quotes::load($company, $id)->job_id;

    return [$company, $id, $job, Jobs::load($company, $job)->customer_person_id];
}

function portalQuoteToken(Company $company, string $job, string $person): string
{
    return app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $person);
}

/**
 * Formulář „Přijímám“, jak ho stránka vykreslila.
 *
 * @return array<string, string>
 */
function portalQuoteAcceptForm(string $token): array
{
    return portalQuoteForm($token, 'accept') ?? throw new LogicException('Stránka přijetí nenabízí.');
}

/**
 * Skrytá pole formuláře kroku `$step`, jak je stránka vykreslila; `null`, když ho stránka nemá.
 *
 * @return array<string, string>|null
 */
function portalQuoteForm(string $token, string $step): ?array
{
    return PortalForms::find(test(), $token, $step);
}

/** @param  array<string, string>  $form */
function portalQuoteAccept(string $token, array $form): TestResponse
{
    return test()->post("/p/{$token}", $form);
}

it('stránka ukáže poslední odeslanou verzi ze snímku: položky, částku s větou o dani a platnost, koncept ne', function () {
    [$company, $id, $job, $customer] = portalQuoteScene();
    expect(Quotes::run($company, new EditQuote($id, 2, Quotes::content('Jen obývák')))->ok())->toBeTrue();

    $this->get('/p/'.portalQuoteToken($company, $job, $customer))->assertOk()
        ->assertSeeInOrder(['Nabídka', 'Pokládka vinylu', '20 m²', '7 000 Kč', 'Celkem k úhradě 7 000 Kč', 'Platí do 5. prosince.'])
        ->assertDontSee('Jen obývák');
});

it('přijetí se nabídne každému s odkazem, i příjemci bez mobilního čísla, a projde jedním krokem bez SMS', function () {
    $company = Companies::create('Hájek podlahy');
    $id = Quotes::create($company, '222123456');
    expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue();
    $job = Quotes::load($company, $id)->job_id;
    $token = portalQuoteToken($company, $job, Jobs::load($company, $job)->customer_person_id);
    $form = portalQuoteAcceptForm($token);

    expect(array_keys($form))->toBe(['step', 'subject', 'key'])->and(portalQuoteForm($token, 'ask'))->not->toBeNull();
    portalQuoteAccept($token, $form)->assertRedirect("/p/{$token}")->assertStatus(303);

    expect(Quotes::load($company, $id)->state)->toBe(Quote::ACCEPTED);
});

it('zákazník i kontaktní osoba přijmou verzi, kterou stránka ukázala, a stránka pak řekne, že je přijatá', function (bool $viaContact) {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $author = $customer;
    if ($viaContact) {
        $author = People::create($company, 'Petr Výbor', '+420777000222');
        Jobs::run($company, new AddJobContact($job, $author));
    }
    $token = portalQuoteToken($company, $job, $author);
    $form = portalQuoteAcceptForm($token);

    portalQuoteAccept($token, $form)->assertRedirect("/p/{$token}")->assertStatus(303);
    $quote = Quotes::load($company, $id);

    expect($quote->state)->toBe(Quote::ACCEPTED)
        ->and($quote->accepted_revision_id)->toBe($form['subject'])
        ->and($form['subject'])->toBe(Quotes::revision($company, $id)->id)
        ->and(portalQuoteForm($token, 'accept'))->toBeNull();
    $this->get("/p/{$token}")->assertSee('Nabídku jste přijali.');
})->with(['zákazník' => [false], 'kontaktní osoba' => [true]]);

it('dvojí odeslání téhož formuláře přijme nabídku jednou a podruhé jen přehraje výsledek; jiný formulář ne', function () {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $token = portalQuoteToken($company, $job, $customer);
    $form = portalQuoteAcceptForm($token);

    portalQuoteAccept($token, $form)->assertStatus(303);
    $acceptedAt = Quotes::load($company, $id)->accepted_at;
    $this->travel(11)->minutes();
    portalQuoteAccept($token, $form)->assertStatus(303);
    // Nový klíč už je nové přijetí: nabídka na ně nečeká.
    portalQuoteAccept($token, [...$form, 'key' => (string) Str::uuid7()])->assertStatus(422)
        ->assertSee(__('portal.rejection.quote_not_awaiting_acceptance'));

    expect(Quotes::load($company, $id)->state)->toBe(Quote::ACCEPTED)
        ->and(Quotes::load($company, $id)->accepted_at?->equalTo($acceptedAt))->toBeTrue();
});

it('když mezitím odešla novější verze, přijetí ukázané verze se neprovede a zákazník dostane text pro sebe', function () {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $token = portalQuoteToken($company, $job, $customer);
    $form = portalQuoteAcceptForm($token);
    expect(Quotes::run($company, new EditQuote($id, 2, Quotes::content('Jen obývák')))->ok())->toBeTrue()
        ->and(Quotes::run($company, SendQuote::direct($id, 3))->ok())->toBeTrue();

    portalQuoteAccept($token, $form)->assertStatus(422)->assertSee(__('portal.rejection.quote_changed'))->assertSee('Jen obývák');

    expect(Quotes::load($company, $id)->state)->toBe(Quote::SENT);
});

it('řemeslník nabídku upravuje: stránka to řekne, přijetí nenabídne a starý formulář ho neprovede; po odeslání jde přijmout nová', function () {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $token = portalQuoteToken($company, $job, $customer);
    $form = portalQuoteAcceptForm($token);
    expect(Quotes::run($company, new EditQuote($id, 2, Quotes::content('Jen obývák')))->ok())->toBeTrue();

    $this->get("/p/{$token}")->assertOk()->assertSee(__('portal.quote.state.updating'));
    expect(portalQuoteForm($token, 'accept'))->toBeNull()
        ->and(portalQuoteForm($token, 'ask'))->not->toBeNull();
    portalQuoteAccept($token, $form)->assertStatus(422)->assertSee(__('portal.rejection.quote_newer_version_waiting'));
    expect(Quotes::load($company, $id)->state)->toBe(Quote::SENT)
        ->and(Quotes::run($company, SendQuote::direct($id, 3))->ok())->toBeTrue();

    $new = portalQuoteAcceptForm($token);
    portalQuoteAccept($token, $new)->assertStatus(303);

    expect($new['subject'])->toBe(Quotes::revision($company, $id)->id)->not->toBe($form['subject'])
        ->and(Quotes::load($company, $id)->accepted_revision_id)->toBe($new['subject']);
});

it('nabídku, kterou řemeslník upravuje, zákazník odmítnout může a řemeslník pak novou verzi pošle', function () {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $token = portalQuoteToken($company, $job, $customer);
    expect(Quotes::run($company, new EditQuote($id, 2, Quotes::content('Jen obývák')))->ok())->toBeTrue();

    $this->post("/p/{$token}", portalQuoteForm($token, 'decline') ?? throw new LogicException('Stránka odmítnutí nenabízí.'))->assertStatus(303);

    expect(Quotes::load($company, $id)->state)->toBe(Quote::DECLINED)
        ->and(Quotes::run($company, SendQuote::direct($id, 4))->ok())->toBeTrue()
        ->and(portalQuoteForm($token, 'accept'))->not->toBeNull();
});

it('po platnosti stránka řekne, že uplynula, „Přijímám“ nenabídne a formulář z předchozího dne přijetí neprovede', function () {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $token = portalQuoteToken($company, $job, $customer);
    $this->travelTo(CarbonImmutable::parse('2026-12-05 23:58', 'Europe/Prague'));
    $form = portalQuoteAcceptForm($token);
    $this->travelTo(CarbonImmutable::parse('2026-12-06 00:01', 'Europe/Prague'));

    $this->get("/p/{$token}")->assertSee(__('portal.quote.state.lapsed'));
    expect(portalQuoteForm($token, 'accept'))->toBeNull();
    portalQuoteAccept($token, $form)->assertStatus(422)->assertSee(__('portal.rejection.quote_not_awaiting_acceptance'));

    expect(Quotes::load($company, $id)->state)->toBe(Quote::SENT);
});

it('po stažení (#1541) stránka řekne, že nabídka neplatí, „Přijímám“ nenabídne a formulář otevřený před stažením nic nepřijme', function () {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $token = portalQuoteToken($company, $job, $customer);
    $form = portalQuoteAcceptForm($token);

    expect(Quotes::run($company, new WithdrawQuote($id, 2))->ok())->toBeTrue();

    $this->get("/p/{$token}")->assertSee(__('portal.quote.state.closed'));
    expect(portalQuoteForm($token, 'accept'))->toBeNull()
        ->and(portalQuoteForm($token, 'ask'))->not->toBeNull();
    portalQuoteAccept($token, $form)->assertStatus(422)->assertSee(__('portal.rejection.quote_withdrawn'));

    expect(Quotes::load($company, $id)->state)->toBe(Quote::WITHDRAWN);
});

it('ručně poslaný formulář nepřijme verzi, kterou stránka k přijetí nenabízí: přijatou ani bez pravdivé věty o dani', function (Closure $change) {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $token = portalQuoteToken($company, $job, $customer);
    $change($company, $id);
    $form = ['step' => 'accept', 'subject' => Quotes::revision($company, $id)->id, 'key' => (string) Str::uuid7()];
    $before = Quotes::load($company, $id)->state;

    expect(portalQuoteForm($token, 'accept'))->toBeNull();
    portalQuoteAccept($token, $form)->assertStatus(422)->assertSee(__('portal.rejection.quote_not_awaiting_acceptance'));

    expect(Quotes::load($company, $id)->state)->toBe($before);
})->with([
    'přijatá' => [fn (Company $company, string $id) => Quotes::setState($company, $id, Quote::ACCEPTED)],
    'daň zčásti v částce a zčásti ji odvede zákazník' => [function (Company $company, string $id) {
        expect(Quotes::run($company, new EditQuote($id, 2, new QuoteContent([
            new QuoteLine('Materiál', '1.000', Unit::Piece, 100000, 'standard', 'standard', 'said'),
            new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 35000, 'reverse_charge_92e', null, 'said'),
        ], 'net', '2026-11-05', '2026-12-05')))->ok())->toBeTrue()
            ->and(Quotes::run($company, SendQuote::direct($id, 3))->ok())->toBeTrue();
    }],
]);

it('předmětem přijetí je jen odeslaná verze nabídky zakázky odkazu, jinak stránka neplatného odkazu', function (Closure $subject) {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $token = portalQuoteToken($company, $job, $customer);

    portalQuoteAccept($token, ['step' => 'accept', 'subject' => $subject($company, $id), 'key' => (string) Str::uuid7()])
        ->assertNotFound()->assertSee('Tento odkaz už neplatí');

    expect(Quotes::load($company, $id)->state)->toBe(Quote::SENT);
})->with([
    'verze nabídky jiné zakázky' => [function (Company $company) {
        $other = Quotes::create($company, '777999888');
        expect(Quotes::run($company, SendQuote::direct($other, 1))->ok())->toBeTrue();

        return Quotes::revision($company, $other)->id;
    }],
    'rozpracovaný koncept nad odeslanou verzí' => [function (Company $company, string $id) {
        expect(Quotes::run($company, new EditQuote($id, 2, Quotes::content('Jen obývák')))->ok())->toBeTrue();

        return Quotes::revision($company, $id)->id;
    }],
    'ID nabídky místo verze' => [fn (Company $company, string $id) => $id],
    'neznámé ID' => [fn () => (string) Str::uuid7()],
    'není UUID' => [fn () => 'nabidka-1'],
]);

/**
 * Nabídka na stránce z verze se snímkem o jedné položce za 7 000 Kč, bez databáze; `$line` přepíše pole položky.
 *
 * @param  array<string, mixed>  $line
 */
function portalQuoteOf(string $state, string $vatMode = 'non_payer', ?string $validUntil = null, array $line = []): PortalQuote
{
    $quote = new Quote(['state' => $state]);
    $quote->id = (string) Str::uuid7();
    $totals = ['payable' => 700000, 'vat' => 0, 'recap' => [['vat_mode' => $vatMode]], 'lines' => [['total' => 700000]]];
    $revision = new QuoteRevision(['currency' => 'CZK', 'valid_until' => $validUntil, 'totals' => $totals]);
    $revision->id = (string) Str::uuid7();
    $line = ['position' => 1, 'name' => 'Pokládka vinylu', 'quantity' => '20.000', 'unit' => 'square_metre', ...$line];

    return PortalQuote::of($quote, $revision, [$line], LocalDate::fromString('2026-11-20'));
}

it('množství položky je číslo k přečtení s jednotkou; co verze nemá nebo aplikace nezná, chybí (#292)', function (array $line, string $quantity) {
    expect(portalQuoteOf(Quote::SENT, line: $line)->lines[0]['quantity'])->toBe($quantity);
})->with([
    'celé množství' => [[], '20 m²'],
    'desetinné s tisíci' => [['quantity' => '1000.500', 'unit' => 'metre'], '1 000,5 m'],
    'jednotka, kterou aplikace nezná' => [['unit' => 'loket'], '20'],
    'bez jednotky' => [['unit' => null], '20'],
    'bez množství' => [['quantity' => null, 'unit' => 'hour'], 'h'],
    'bez množství i jednotky' => [['quantity' => null, 'unit' => null], ''],
]);

it('bez pravdivé věty o dani stránka neřekne žádnou částku, ani u položek, a „Přijímám“ nenabídne', function (string $vatMode, bool $priced) {
    $quote = portalQuoteOf(Quote::SENT, $vatMode);
    $html = view('portal.page', ['page' => new PortalPage('Hájek podlahy', 'Podlaha', [], 'Bára', [$quote])])->render();

    expect($quote->acceptKey !== null)->toBe($priced)
        ->and($quote->total)->toBe($priced ? '7 000 Kč' : null)
        ->and($quote->lines[0]['amount'])->toBe($priced ? '7 000 Kč' : null)
        ->and(str_contains($html, __('portal.quote.no_total')))->toBe(! $priced)
        ->and(str_contains($html, '7 000 Kč'))->toBe($priced);
})->with([
    'neplátce' => ['non_payer', true],
    'režim, který registr nezná' => ['neznamy', false],
]);

it('stav nabídky: přijatá má přednost před uplynutím, mimo čekání se „Přijímám“ ani „Odmítám“ nenabízí', function (string $state, ?string $validUntil, ?string $shown) {
    $quote = portalQuoteOf($state, validUntil: $validUntil);

    expect($quote->state)->toBe($shown)
        ->and($quote->acceptKey !== null)->toBe($shown === null)
        ->and($quote->declineKey !== null)->toBe($shown === null)
        ->and($quote->acceptKey)->not->toBe($quote->questionKey);
})->with([
    'čeká' => [Quote::SENT, '2026-11-20', null],
    'po platnosti' => [Quote::SENT, '2026-11-19', 'lapsed'],
    'přijatá i po platnosti' => [Quote::ACCEPTED, '2026-11-19', 'accepted'],
    'odmítnutá' => [Quote::DECLINED, null, 'declined'],
    'prošlá' => [Quote::EXPIRED, null, 'closed'],
    'stažená' => [Quote::WITHDRAWN, '2026-11-20', 'closed'],
]);

it('dvě nabídky na stránce ukážou každá jen své položky a název položky se neprovede jako HTML', function () {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $other = CompanyActions::run($company, new CreateQuote($job, Quotes::content('<script>alert(1)</script>')))->data['quote_id'];
    expect(Quotes::run($company, SendQuote::direct($other, 1))->ok())->toBeTrue();
    $html = new DOMDocument;
    $page = $this->get('/p/'.portalQuoteToken($company, $job, $customer))->assertOk()
        ->assertSee('<script>alert(1)</script>')->assertDontSee('<script>alert(1)</script>', false);
    @$html->loadHTML('<?xml encoding="utf-8"?>'.$page->content());
    $sections = array_map(fn (DOMNode $section) => $section->textContent, iterator_to_array((new DOMXPath($html))->query('//section') ?: []));

    expect($sections)->toHaveCount(2)
        ->and($sections[0])->toContain('Pokládka vinylu')->not->toContain('alert(1)')
        ->and($sections[1])->toContain('alert(1)')->not->toContain('Pokládka vinylu');
});

it('dotaz a přijetí z téže stránky mají různé klíče: po dotazu přijetí projde', function () {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $token = portalQuoteToken($company, $job, $customer);
    $ask = portalQuoteForm($token, 'ask') ?? throw new LogicException('Stránka dotaz nenabízí.');
    $accept = portalQuoteAcceptForm($token);

    test()->post("/p/{$token}", [...$ask, 'text' => 'Platí to i pro chodbu?'])->assertStatus(303);
    expect($accept['key'])->not->toBe($ask['key']);
    portalQuoteAccept($token, $accept)->assertStatus(303);

    expect(Quotes::load($company, $id)->state)->toBe(Quote::ACCEPTED);
});

it('položky verze jdou v pořadí položek, ne v pořadí uložení, a k nim jejich částky ze snímku', function () {
    $company = Companies::create('Hájek podlahy');
    $id = Quotes::create($company);
    expect(Quotes::run($company, new EditQuote($id, 1, Quotes::fixture(['lines' => [
        ['description' => 'Lepidlo', 'quantity' => '1', 'unit_price' => 120000, 'vat_mode' => 'non_payer'],
        ['description' => 'Pokládka', 'quantity' => '2', 'unit_price' => 350000, 'vat_mode' => 'non_payer'],
    ], 'price_basis' => 'net', 'taxable_date' => '2026-11-05', 'payment_method' => 'cashless'])))->ok())->toBeTrue();
    // Položky konceptu uložené obráceně: čtení je musí seřadit podle `position`, ne podle pořadí v tabulce.
    $draft = Quotes::revision($company, $id)->id;
    $owner = DB::connection(Connections::OWNER);
    $rows = $owner->table('quote_lines')->where('revision_id', $draft)->orderByDesc('position')->get()->map(fn ($row) => (array) $row)->all();
    $owner->table('quote_lines')->where('revision_id', $draft)->delete();
    $owner->table('quote_lines')->insert($rows);
    expect(Quotes::run($company, SendQuote::direct($id, 2))->ok())->toBeTrue();
    $revision = Quotes::revision($company, $id);

    $lines = CompanyContext::run($company->id, fn () => QuoteRevision::linesOf([$revision->id]))[$revision->id];
    // Stránka řadí sama podle `position`, i když dostane položky v jiném pořadí.
    $quote = PortalQuote::of(Quotes::load($company, $id), $revision, array_reverse($lines), LocalDate::fromString('2026-11-20'));

    expect(array_column($lines, 'name'))->toBe(['Lepidlo', 'Pokládka'])
        ->and(array_map(fn (array $line) => [$line['name'], $line['amount']], $quote->lines))->toBe([['Lepidlo', '1 200 Kč'], ['Pokládka', '7 000 Kč']]);
});
