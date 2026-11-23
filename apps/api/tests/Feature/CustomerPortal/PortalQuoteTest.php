<?php

use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Page\PortalPage;
use App\Domain\CustomerPortal\Page\PortalQuote;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Sms\Drivers\Fake\FakeSmsSender;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;
use Tests\Support\Rules;

/*
 * Nabídka v portálu (#274, část C): stránka ukáže poslední odeslanou verzi ze snímku (položky, částku s větou
 * o dani, platnost, stav) a „Přijímám“ přijme verzi, kterou stránka ukázala (`AcceptQuote`). Přijetí se nabídne
 * i provede jen s jednorázovým kódem z SMS (ADR 0005, část E); testy přijetí si ho nechají poslat jako zákazník
 * a přečtou ho z falešného ovladače SMS. Kód sám testuje `PortalAcceptanceCodeTest`.
 */

beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Europe/Prague')));

/** Odeslaná nabídka u nové zakázky; vrací firmu, nabídku, zakázku a jejího zákazníka. */
function portalQuoteScene(): array
{
    $company = Companies::create('Hájek podlahy');
    $id = Quotes::create($company);
    expect(Quotes::run($company, new SendQuote($id, 1))->ok())->toBeTrue();
    $job = Quotes::load($company, $id)->job_id;

    return [$company, $id, $job, Jobs::load($company, $job)->customer_person_id];
}

function portalQuoteToken(Company $company, string $job, string $person): string
{
    return app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $person);
}

/**
 * „Přijímám“ jako zákazník: vyžádá kód (`request_code`) a vrátí formulář přijetí, který stránka pak ukázala,
 * s kódem z poslední SMS na `$phone` (falešný ovladač SMS).
 *
 * @return array<string, string>
 */
function portalQuoteWithCode(string $token, string $phone = '+420777123456'): array
{
    $request = portalQuoteForm($token, 'request_code') ?? throw new LogicException('Stránka přijetí nenabízí.');
    test()->post("/p/{$token}", $request)->assertStatus(303);
    $form = portalQuoteForm($token, 'accept') ?? throw new LogicException('Stránka pole kódu neukázala.');

    return [...$form, 'code' => portalQuoteSentCode($phone)];
}

/** Kód z poslední SMS na číslo: šest číslic, strukturovaný identifikátor, ne přirozený jazyk. */
function portalQuoteSentCode(string $phone): string
{
    preg_match('/\b(\d{6})\b/', app(FakeSmsSender::class)->lastTo($phone) ?? '', $match);

    return $match[1] ?? throw new LogicException("Na {$phone} kód nepřišel.");
}

/**
 * Skrytá pole formuláře kroku `$step`, jak je stránka vykreslila; `null`, když ho stránka nemá.
 *
 * @return array<string, string>|null
 */
function portalQuoteForm(string $token, string $step): ?array
{
    $html = new DOMDocument;
    @$html->loadHTML('<?xml encoding="utf-8"?>'.test()->get("/p/{$token}")->assertOk()->content());
    $xpath = new DOMXPath($html);
    $form = $xpath->query("//form[input[@name='step'][@value='{$step}']]")->item(0);
    if ($form === null) {
        return null;
    }
    $fields = [];
    foreach ($xpath->query('.//input', $form) ?: [] as $input) {
        if ($input instanceof DOMElement) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
    }

    return $fields;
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

it('příjemci bez mobilního čísla stránka „Přijímám“ nenabízí, kroky kódu a přijetí neexistují a dotaz zůstává', function (string $step) {
    $company = Companies::create('Hájek podlahy');
    $id = Quotes::create($company, '222123456');
    expect(Quotes::run($company, new SendQuote($id, 1))->ok())->toBeTrue();
    $job = Quotes::load($company, $id)->job_id;
    $token = portalQuoteToken($company, $job, Jobs::load($company, $job)->customer_person_id);
    $form = ['step' => $step, 'subject' => Quotes::revision($company, $id)->id, 'key' => (string) Str::uuid7(), 'code' => '123456'];

    expect(portalQuoteForm($token, 'request_code'))->toBeNull()->and(portalQuoteForm($token, 'accept'))->toBeNull()
        ->and(portalQuoteForm($token, 'ask'))->not->toBeNull();
    portalQuoteAccept($token, $form)->assertNotFound()->assertSee('Tento odkaz už neplatí');

    expect(Quotes::load($company, $id)->state)->toBe(Quote::SENT)->and(app(FakeSmsSender::class)->sent())->toBe([]);
})->with(['vyžádání kódu' => ['request_code'], 'přijetí' => ['accept']]);

it('špatný kód přijetí neprovede, zákazník dostane text pro špatný kód a pole kódu zůstane', function () {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $token = portalQuoteToken($company, $job, $customer);
    $form = portalQuoteWithCode($token);
    $wrong = str_pad((string) (((int) $form['code'] + 1) % 1000000), 6, '0', STR_PAD_LEFT);

    portalQuoteAccept($token, [...$form, 'code' => $wrong])->assertStatus(422)->assertSee(__('portal.rejection.acceptance_code_wrong'));

    expect(Quotes::load($company, $id)->state)->toBe(Quote::SENT)->and(portalQuoteForm($token, 'accept')['key'] ?? null)->toBe($form['key']);
});

it('zákazník i kontaktní osoba s kódem přijmou verzi, kterou stránka ukázala, a stránka pak řekne, že je přijatá', function (bool $viaContact) {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $author = $customer;
    if ($viaContact) {
        $author = People::create($company, 'Petr Výbor', '+420777000222');
        Jobs::run($company, new AddJobContact($job, $author));
    }
    $token = portalQuoteToken($company, $job, $author);
    // Kód jde na číslo příjemce odkazu: kontaktní osobě, ne zákazníkovi zakázky.
    $form = portalQuoteWithCode($token, $viaContact ? '+420777000222' : '+420777123456');

    portalQuoteAccept($token, $form)->assertRedirect("/p/{$token}")->assertStatus(303);
    $quote = Quotes::load($company, $id);

    expect($quote->state)->toBe(Quote::ACCEPTED)
        ->and($quote->accepted_revision_id)->toBe($form['subject'])
        ->and($form['subject'])->toBe(Quotes::revision($company, $id)->id)
        ->and(portalQuoteForm($token, 'accept'))->toBeNull()
        ->and(portalQuoteForm($token, 'request_code'))->toBeNull()
        ->and(app(FakeSmsSender::class)->sent())->toHaveCount(1);
    $this->get("/p/{$token}")->assertSee('Nabídku jste přijali.');
})->with(['zákazník' => [false], 'kontaktní osoba' => [true]]);

it('dvojí odeslání téhož formuláře se skutečným kódem přijme nabídku jednou a podruhé jen přehraje výsledek', function () {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $token = portalQuoteToken($company, $job, $customer);
    $form = portalQuoteWithCode($token);

    portalQuoteAccept($token, $form)->assertStatus(303);
    portalQuoteAccept($token, $form)->assertStatus(303);
    // I po platnosti kódu: přijetí s ním už proběhlo, takže týž formulář jen přehraje výsledek; jiný kód ne.
    $this->travel(11)->minutes();
    portalQuoteAccept($token, $form)->assertStatus(303);
    portalQuoteAccept($token, [...$form, 'code' => '00000'])->assertStatus(422)->assertSee(__('portal.rejection.acceptance_code_missing'));

    expect(Quotes::load($company, $id)->state)->toBe(Quote::ACCEPTED);
});

it('když mezitím odešla novější verze, přijetí ukázané verze se neprovede a zákazník dostane text pro sebe', function () {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $token = portalQuoteToken($company, $job, $customer);
    $form = portalQuoteWithCode($token);
    expect(Quotes::run($company, new EditQuote($id, 2, Quotes::content('Jen obývák')))->ok())->toBeTrue()
        ->and(Quotes::run($company, new SendQuote($id, 3))->ok())->toBeTrue();

    portalQuoteAccept($token, $form)->assertStatus(422)->assertSee(__('portal.rejection.quote_changed'))->assertSee('Jen obývák');

    expect(Quotes::load($company, $id)->state)->toBe(Quote::SENT);
});

it('po platnosti stránka řekne, že uplynula, „Přijímám“ nenabídne, kód nepošle a přijetí kódem z předchozího dne se neprovede', function () {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $token = portalQuoteToken($company, $job, $customer);
    $request = portalQuoteForm($token, 'request_code') ?? throw new LogicException('Stránka přijetí nenabízí.');
    $this->travelTo(CarbonImmutable::parse('2026-12-05 23:58', 'Europe/Prague'));
    $form = portalQuoteWithCode($token);
    $this->travelTo(CarbonImmutable::parse('2026-12-06 00:01', 'Europe/Prague'));

    $this->get("/p/{$token}")->assertSee(__('portal.quote.state.lapsed'));
    expect(portalQuoteForm($token, 'accept'))->toBeNull()->and(portalQuoteForm($token, 'request_code'))->toBeNull();
    portalQuoteAccept($token, $form)->assertStatus(422)->assertSee(__('portal.rejection.quote_not_awaiting_acceptance'));
    portalQuoteAccept($token, $request)->assertStatus(422)->assertSee(__('portal.rejection.quote_not_awaiting_acceptance'));

    expect(Quotes::load($company, $id)->state)->toBe(Quote::SENT)->and(app(FakeSmsSender::class)->sent())->toHaveCount(1);
});

it('předmětem kódu i přijetí je jen odeslaná verze nabídky zakázky odkazu, jinak stránka neplatného odkazu', function (Closure $subject, string $step) {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $token = portalQuoteToken($company, $job, $customer);

    portalQuoteAccept($token, ['step' => $step, 'subject' => $subject($company, $id), 'key' => (string) Str::uuid7(), 'code' => '123456'])
        ->assertNotFound()->assertSee('Tento odkaz už neplatí');

    expect(Quotes::load($company, $id)->state)->toBe(Quote::SENT)->and(app(FakeSmsSender::class)->sent())->toBe([]);
})->with([
    'verze nabídky jiné zakázky' => [function (Company $company) {
        $other = Quotes::create($company, '777999888');
        expect(Quotes::run($company, new SendQuote($other, 1))->ok())->toBeTrue();

        return Quotes::revision($company, $other)->id;
    }],
    'rozpracovaný koncept nad odeslanou verzí' => [function (Company $company, string $id) {
        expect(Quotes::run($company, new EditQuote($id, 2, Quotes::content('Jen obývák')))->ok())->toBeTrue();

        return Quotes::revision($company, $id)->id;
    }],
    'ID nabídky místo verze' => [fn (Company $company, string $id) => $id],
    'neznámé ID' => [fn () => (string) Str::uuid7()],
    'není UUID' => [fn () => 'nabidka-1'],
])->with(['vyžádání kódu' => ['request_code'], 'přijetí' => ['accept']]);

/** Nabídka na stránce z verze se snímkem o jedné položce za 7 000 Kč, bez databáze. */
function portalQuoteOf(string $state, string $vatMode = 'non_payer', ?string $validUntil = null): PortalQuote
{
    $quote = new Quote(['state' => $state]);
    $quote->id = (string) Str::uuid7();
    $totals = ['payable' => 700000, 'vat' => 0, 'recap' => [['vat_mode' => $vatMode]], 'lines' => [['total' => 700000]]];
    $revision = new QuoteRevision(['currency' => 'CZK', 'valid_until' => $validUntil, 'totals' => $totals]);
    $revision->id = (string) Str::uuid7();
    $line = ['position' => 1, 'name' => 'Pokládka vinylu', 'quantity' => '20.000', 'unit' => 'square_metre'];

    return PortalQuote::of($quote, $revision, [$line], LocalDate::fromString('2026-11-20'), offersAcceptance: true);
}

it('bez pravdivé věty o dani stránka neřekne žádnou částku, ani u položek, a „Přijímám“ nenabídne', function (string $vatMode, bool $priced) {
    $quote = portalQuoteOf(Quote::SENT, $vatMode);
    $html = view('portal.page', ['page' => new PortalPage('Hájek podlahy', 'Podlaha', [], 'Bára', [$quote])])->render();

    expect($quote->requestKey !== null)->toBe($priced)
        ->and($quote->total)->toBe($priced ? '7 000 Kč' : null)
        ->and($quote->lines[0]['amount'])->toBe($priced ? '7 000 Kč' : null)
        ->and(str_contains($html, __('portal.quote.no_total')))->toBe(! $priced)
        ->and(str_contains($html, '7 000 Kč'))->toBe($priced);
})->with([
    'neplátce' => ['non_payer', true],
    'režim, který registr nezná' => ['neznamy', false],
]);

it('stav nabídky: přijatá má přednost před uplynutím, mimo čekání se „Přijímám“ nenabízí', function (string $state, ?string $validUntil, ?string $shown) {
    $quote = portalQuoteOf($state, validUntil: $validUntil);

    expect($quote->state)->toBe($shown)
        ->and($quote->requestKey !== null)->toBe($shown === null)
        ->and($quote->requestKey)->not->toBe($quote->questionKey);
})->with([
    'čeká' => [Quote::SENT, '2026-11-20', null],
    'po platnosti' => [Quote::SENT, '2026-11-19', 'lapsed'],
    'přijatá i po platnosti' => [Quote::ACCEPTED, '2026-11-19', 'accepted'],
    'odmítnutá' => [Quote::DECLINED, null, 'closed'],
    'prošlá' => [Quote::EXPIRED, null, 'closed'],
]);

it('dvě nabídky na stránce ukážou každá jen své položky a název položky se neprovede jako HTML', function () {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $other = CompanyActions::run($company, new CreateQuote($job, Quotes::content('<script>alert(1)</script>')))->data['quote_id'];
    expect(Quotes::run($company, new SendQuote($other, 1))->ok())->toBeTrue();
    $html = new DOMDocument;
    $page = $this->get('/p/'.portalQuoteToken($company, $job, $customer))->assertOk()
        ->assertSee('<script>alert(1)</script>')->assertDontSee('<script>alert(1)</script>', false);
    @$html->loadHTML('<?xml encoding="utf-8"?>'.$page->content());
    $sections = array_map(fn (DOMNode $section) => $section->textContent, iterator_to_array((new DOMXPath($html))->query('//section') ?: []));

    expect($sections)->toHaveCount(2)
        ->and($sections[0])->toContain('Pokládka vinylu')->not->toContain('alert(1)')
        ->and($sections[1])->toContain('alert(1)')->not->toContain('Pokládka vinylu');
});

it('dotaz a vyžádání kódu z téže stránky mají různé klíče: po dotazu přijetí s kódem projde', function () {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $token = portalQuoteToken($company, $job, $customer);
    $ask = portalQuoteForm($token, 'ask') ?? throw new LogicException('Stránka dotaz nenabízí.');
    $request = portalQuoteForm($token, 'request_code') ?? throw new LogicException('Stránka přijetí nenabízí.');

    test()->post("/p/{$token}", [...$ask, 'text' => 'Platí to i pro chodbu?'])->assertStatus(303);
    expect($request['key'])->not->toBe($ask['key']);
    portalQuoteAccept($token, portalQuoteWithCode($token))->assertStatus(303);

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
    expect(Quotes::run($company, new SendQuote($id, 2))->ok())->toBeTrue();
    $revision = Quotes::revision($company, $id);

    $lines = CompanyContext::run($company->id, fn () => QuoteRevision::linesOf([$revision->id]))[$revision->id];
    // Stránka řadí sama podle `position`, i když dostane položky v jiném pořadí.
    $quote = PortalQuote::of(Quotes::load($company, $id), $revision, array_reverse($lines), LocalDate::fromString('2026-11-20'), false);

    expect(array_column($lines, 'name'))->toBe(['Lepidlo', 'Pokládka'])
        ->and(array_map(fn (array $line) => [$line['name'], $line['amount']], $quote->lines))->toBe([['Lepidlo', '1 200 Kč'], ['Pokládka', '7 000 Kč']]);
});
