<?php

use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Page\PortalQuote;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\CustomerPortal\Quotes\Steps\Accept\AcceptanceCode;
use App\Domain\CustomerPortal\Steps\PortalStepInput;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;
use Tests\Support\Rules;

/*
 * Nabídka v portálu (#274, část C): stránka ukáže poslední odeslanou verzi ze snímku (položky, částku s větou
 * o dani, platnost, stav) a „Přijímám“ přijme verzi, kterou stránka ukázala (`AcceptQuote`). Přijetí se nabídne
 * i provede jen s jednorázovým kódem (ADR 0005); dokud část E není, portál ho nemá (`NoAcceptanceCode`),
 * testy přijetí proto dosadí kód, který platí.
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

/** Kód před přijetím, jako by ho část E vydala a zákazník ho prokázal (`$proven`). */
function portalQuoteCode(bool $proven = true): void
{
    app()->instance(AcceptanceCode::class, new readonly class($proven) implements AcceptanceCode
    {
        public function __construct(private bool $proven) {}

        public function offered(): bool
        {
            return true;
        }

        public function proven(PortalLink $link, PortalStepInput $input): bool
        {
            return $this->proven;
        }
    });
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

it('bez jednorázového kódu stránka „Přijímám“ nenabízí a krok přijetí neexistuje', function () {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $token = portalQuoteToken($company, $job, $customer);
    $form = ['step' => 'accept', 'subject' => Quotes::revision($company, $id)->id, 'key' => (string) Str::uuid7()];

    expect(portalQuoteForm($token, 'accept'))->toBeNull()->and(portalQuoteForm($token, 'ask'))->not->toBeNull();
    portalQuoteAccept($token, $form)->assertNotFound()->assertSee('Tento odkaz už neplatí');
    portalQuoteCode(proven: false);
    portalQuoteAccept($token, $form)->assertNotFound();

    expect(Quotes::load($company, $id)->state)->toBe(Quote::SENT);
});

it('zákazník i kontaktní osoba s kódem přijmou verzi, kterou stránka ukázala, a stránka pak řekne, že je přijatá', function (bool $viaContact) {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $author = $customer;
    if ($viaContact) {
        $author = People::create($company, 'Petr Výbor', '+420777000222');
        Jobs::run($company, new AddJobContact($job, $author));
    }
    $token = portalQuoteToken($company, $job, $author);
    portalQuoteCode();
    $form = portalQuoteForm($token, 'accept') ?? throw new LogicException('Stránka přijetí nenabízí.');

    portalQuoteAccept($token, $form)->assertRedirect("/p/{$token}")->assertStatus(303);
    $quote = Quotes::load($company, $id);

    expect($quote->state)->toBe(Quote::ACCEPTED)
        ->and($quote->accepted_revision_id)->toBe($form['subject'])
        ->and($form['subject'])->toBe(Quotes::revision($company, $id)->id)
        ->and(portalQuoteForm($token, 'accept'))->toBeNull();
    $this->get("/p/{$token}")->assertSee('Nabídku jste přijali.');
})->with(['zákazník' => [false], 'kontaktní osoba' => [true]]);

it('dvojí odeslání téhož formuláře přijme nabídku jednou a podruhé jen přehraje výsledek', function () {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $token = portalQuoteToken($company, $job, $customer);
    portalQuoteCode();
    $form = portalQuoteForm($token, 'accept') ?? throw new LogicException('Stránka přijetí nenabízí.');

    portalQuoteAccept($token, $form)->assertStatus(303);
    portalQuoteAccept($token, $form)->assertStatus(303);

    expect(Quotes::load($company, $id)->state)->toBe(Quote::ACCEPTED);
});

it('když mezitím odešla novější verze, přijetí ukázané verze se neprovede a zákazník dostane text pro sebe', function () {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $token = portalQuoteToken($company, $job, $customer);
    portalQuoteCode();
    $form = portalQuoteForm($token, 'accept') ?? throw new LogicException('Stránka přijetí nenabízí.');
    expect(Quotes::run($company, new EditQuote($id, 2, Quotes::content('Jen obývák')))->ok())->toBeTrue()
        ->and(Quotes::run($company, new SendQuote($id, 3))->ok())->toBeTrue();

    portalQuoteAccept($token, $form)->assertStatus(422)->assertSee(__('portal.rejection.quote_changed'))->assertSee('Jen obývák');

    expect(Quotes::load($company, $id)->state)->toBe(Quote::SENT);
});

it('po platnosti stránka řekne, že uplynula, „Přijímám“ nenabídne a přijetí se neprovede', function () {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $token = portalQuoteToken($company, $job, $customer);
    portalQuoteCode();
    $form = ['step' => 'accept', 'subject' => Quotes::revision($company, $id)->id, 'key' => (string) Str::uuid7()];
    $this->travelTo(CarbonImmutable::parse('2026-12-06 08:00', 'Europe/Prague'));

    $this->get("/p/{$token}")->assertSee(__('portal.quote.state.lapsed'));
    expect(portalQuoteForm($token, 'accept'))->toBeNull();
    portalQuoteAccept($token, $form)->assertStatus(422)->assertSee(__('portal.rejection.quote_not_awaiting_acceptance'));

    expect(Quotes::load($company, $id)->state)->toBe(Quote::SENT);
});

it('předmětem přijetí je jen odeslaná verze nabídky zakázky odkazu, jinak stránka neplatného odkazu', function (Closure $subject) {
    [$company, $id, $job, $customer] = portalQuoteScene();
    $token = portalQuoteToken($company, $job, $customer);
    portalQuoteCode();

    portalQuoteAccept($token, ['step' => 'accept', 'subject' => $subject($company, $id), 'key' => (string) Str::uuid7()])
        ->assertNotFound()->assertSee('Tento odkaz už neplatí');

    expect(Quotes::load($company, $id)->state)->toBe(Quote::SENT);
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
]);

it('bez pravdivé věty o dani stránka částku neřekne a „Přijímám“ nenabídne', function (array $recap, bool $offered) {
    $quote = new Quote(['state' => Quote::SENT]);
    $quote->id = (string) Str::uuid7();
    $revision = new QuoteRevision(['currency' => 'CZK', 'valid_until' => null, 'totals' => ['payable' => 700000, 'vat' => 0, 'recap' => $recap, 'lines' => []]]);
    $revision->id = (string) Str::uuid7();

    $page = PortalQuote::of($quote, $revision, [], LocalDate::fromString('2026-11-20'), offersAcceptance: true);

    expect($page->acceptKey !== null)->toBe($offered)
        ->and($page->total)->toBe($offered ? '7 000 Kč' : null);
})->with([
    'neplátce' => [[['vat_mode' => 'non_payer']], true],
    'režim, který registr nezná' => [[['vat_mode' => 'neznamy']], false],
]);
