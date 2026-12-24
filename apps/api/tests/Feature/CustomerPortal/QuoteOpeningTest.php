<?php

use App\Domain\Actions\ActionContext;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Openings\PortalOpenings;
use App\Domain\CustomerPortal\Openings\Quotes\QuoteOpening;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Events\EventLog;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Actions\WithdrawQuote;
use App\Domain\Quotes\Quote;
use App\Support\Random\RandomToken;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsideAction;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Quotes;
use Tests\Support\Rules;

/*
 * Otevření nabídky v portálu jako událost příběhu (tabulka chování #1538): první otevření stránky s odeslanou
 * nabídkou zapíše do logu nabídky `quote.opened` s poslední odeslanou verzí, jen jednou; koncept, odkaz na člověka
 * a neplatný odkaz nic. Jádro je společné s dokladem (`PortalDocumentsTest`).
 */

/** Odeslaná nabídka (verze 1) u nové zakázky; vrací firmu, nabídku, zakázku a zákazníka. */
function quoteOpeningScene(): array
{
    $company = Companies::create('Hájek podlahy');
    $id = Quotes::create($company);
    expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue();
    $job = Quotes::load($company, $id)->job_id;

    return [$company, $id, $job, Jobs::load($company, $job)->customer_person_id];
}

/**
 * Události „otevřel“ nabídky: kdo je zapsal a kterou verzi zákazník viděl.
 *
 * @return list<array{actor_kind: string, revision_no: int, job_id: string}>
 */
function quoteOpenings(Company $company, string $quote): array
{
    return CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'quote.opened')->where('aggregate_id', $quote)
        ->get(['actor_kind', 'payload', 'job_id'])->map(fn (object $row) => ['actor_kind' => $row->actor_kind, 'revision_no' => json_decode($row->payload, true)['revision_no'], 'job_id' => $row->job_id])->all());
}

it('první otevření zapíše „otevřel“ s poslední odeslanou verzí a vazbou na zakázku', function () {
    [$company, $id, $job, $customer] = quoteOpeningScene();
    $token = app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $customer);
    expect(quoteOpenings($company, $id))->toBe([]);

    $this->get("/p/{$token}")->assertOk();

    expect(quoteOpenings($company, $id))->toBe([['actor_kind' => 'customer_link', 'revision_no' => 1, 'job_id' => $job]]);
});

it('opakované otevření nezaloží další událost, ani z druhého odkazu téhož zákazníka', function () {
    [$company, $id, $job, $customer] = quoteOpeningScene();
    $first = app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $customer);
    $second = app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $customer);

    $this->get("/p/{$first}")->assertOk();
    $this->get("/p/{$first}")->assertOk();
    $this->get("/p/{$second}")->assertOk();

    expect(quoteOpenings($company, $id))->toHaveCount(1);
});

it('každá odeslaná nabídka zakázky dostane svou událost; koncept ji nedostane', function () {
    [$company, $id, $job, $customer] = quoteOpeningScene();
    $other = CompanyActions::run($company, new CreateQuote($job, Quotes::content('Lišty')))->data['quote_id'];
    expect(Quotes::run($company, SendQuote::direct($other, 1))->ok())->toBeTrue();
    $draft = CompanyActions::run($company, new CreateQuote($job, Quotes::content('Koncept')))->data['quote_id'];
    $token = app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $customer);

    $this->get("/p/{$token}")->assertOk();

    expect(quoteOpenings($company, $id))->toHaveCount(1)->and(quoteOpenings($company, $other))->toHaveCount(1)
        ->and(quoteOpenings($company, $draft))->toBe([]);
});

it('neplatný nebo odvolaný odkaz nic nezapíše', function () {
    [$company, $id, $job, $customer] = quoteOpeningScene();
    $token = app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $customer);
    $link = app(PortalLinks::class)->open($token);
    expect(app(PortalLinks::class)->revoke(Rules::tradesman($company), $link->id)->ok())->toBeTrue();

    $this->get('/p/'.RandomToken::urlSafe())->assertNotFound();
    $this->get("/p/{$token}")->assertNotFound();

    expect(quoteOpenings($company, $id))->toBe([]);
});

it('odkaz na člověka bez zakázky nabídky neukazuje, tak je neotevírá', function () {
    [$company, $id, , $customer] = quoteOpeningScene();
    $token = RandomToken::urlSafe();
    InsideAction::run($company->id, fn () => PortalLink::query()->create(['id' => (string) Str::uuid7(), 'job_id' => null, 'person_id' => $customer, 'token_hash' => hash('sha256', $token)]));

    $this->get("/p/{$token}")->assertOk();

    expect(quoteOpenings($company, $id))->toBe([])
        ->and(CompanyContext::run($company->id, fn () => (new QuoteOpening)->shown(app(PortalLinks::class)->open($token))))->toBe([]);
});

it('nabídku, kterou mezi vykreslením stránky a zápisem smazal výmaz zákazníka, zápis přeskočí (#1569)', function () {
    [$company, , $job, $customer] = quoteOpeningScene();
    $token = app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $customer);
    $actor = CompanyContext::run($company->id, fn () => app(PortalLinks::class)->actor(app(PortalLinks::class)->open($token)));
    $deleted = (string) Str::uuid7();

    InsideAction::run($company->id, fn () => (new QuoteOpening)->record(new ActionContext($actor, (string) Str::uuid7(), app(EventLog::class)), $deleted));

    expect(quoteOpenings($company, $deleted))->toBe([]);
});

it('druh nabídky je v registru vedle dokladu a po otevření ho registr nehlásí jako neotevřený', function () {
    [$company, $id, $job, $customer] = quoteOpeningScene();
    $token = app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $customer);
    $link = app(PortalLinks::class)->open($token);
    $unopened = fn () => CompanyContext::run($company->id, fn () => app(PortalOpenings::class)->unopened($link));

    expect(app(PortalOpenings::class)->get('quote'))->toBeInstanceOf(QuoteOpening::class)
        ->and($unopened())->toBe(['quote' => [$id]]);

    $this->get("/p/{$token}")->assertOk();

    expect($unopened())->toBe([])->and(Quotes::load($company, $id)->state)->toBe(Quote::SENT);
});

/** Pošle další verzi nabídky `$id` (úprava konceptu nad poslední verzí a odeslání); vrací číslo odeslané verze. */
function quoteOpeningSendNext(Company $company, string $id, bool $send = true): int
{
    expect(Quotes::run($company, new EditQuote($id, Quotes::load($company, $id)->version, Quotes::content('Nová cena')))->ok())->toBeTrue();
    if ($send) {
        expect(Quotes::run($company, SendQuote::direct($id, Quotes::load($company, $id)->version))->ok())->toBeTrue();
    }

    return Quotes::revision($company, $id)->revision_no;
}

/** Číslo verze z posledního `quote.sent` nabídky: s ním se smluvně porovnává `quote.opened` („viděl nejnovější verzi“). */
function quoteOpeningLastSent(Company $company, string $quote): int
{
    return CompanyContext::run($company->id, fn () => (int) json_decode((string) DB::table('domain_events')->where('type', 'quote.sent')->where('aggregate_id', $quote)->orderByDesc('seq')->value('payload'), true)['revision_no']);
}

it('verze 2 odeslaná po otevření: událost zůstává jedna s revision_no 1 a čtečka pozná, že novou verzi zákazník neviděl', function () {
    [$company, $id, $job, $customer] = quoteOpeningScene();
    $token = app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $customer);
    $this->get("/p/{$token}")->assertOk();

    expect(quoteOpeningSendNext($company, $id))->toBe(2);
    $this->get("/p/{$token}")->assertOk();

    $opened = quoteOpenings($company, $id);
    expect($opened)->toHaveCount(1)->and($opened[0]['revision_no'])->toBe(1)
        ->and(quoteOpeningLastSent($company, $id))->toBe(2)->and($opened[0]['revision_no'] === quoteOpeningLastSent($company, $id))->toBeFalse();
});

it('nabídka s víc odeslanými verzemi před otevřením: událost nese poslední odeslanou verzi', function () {
    [$company, $id, $job, $customer] = quoteOpeningScene();
    quoteOpeningSendNext($company, $id);
    $token = app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $customer);

    $this->get("/p/{$token}")->assertOk();

    expect(array_column(quoteOpenings($company, $id), 'revision_no'))->toBe([2])->and(quoteOpeningLastSent($company, $id))->toBe(2);
});

it('koncept nad odeslanou verzí se nečte: událost nese poslední odeslanou verzi', function () {
    [$company, $id, $job, $customer] = quoteOpeningScene();
    expect(quoteOpeningSendNext($company, $id, send: false))->toBe(2);
    $token = app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $customer);

    $this->get("/p/{$token}")->assertOk();

    expect(array_column(quoteOpenings($company, $id), 'revision_no'))->toBe([1]);
});

it('přijatá i odvolaná nabídka, kterou stránka ukazuje, se otevře', function () {
    [$company, $accepted, $job, $customer] = quoteOpeningScene();
    Quotes::setState($company, $accepted, Quote::ACCEPTED);
    $withdrawn = CompanyActions::run($company, new CreateQuote($job, Quotes::content('Lišty')))->data['quote_id'];
    expect(Quotes::run($company, SendQuote::direct($withdrawn, 1))->ok())->toBeTrue()
        ->and(Quotes::run($company, new WithdrawQuote($withdrawn, Quotes::load($company, $withdrawn)->version))->ok())->toBeTrue();
    $token = app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $customer);

    $this->get("/p/{$token}")->assertOk();

    expect(quoteOpenings($company, $accepted))->toHaveCount(1)->and(quoteOpenings($company, $withdrawn))->toHaveCount(1);
});

it('odkaz jiné zakázky ani jiné firmy cizí nabídku neotevře', function () {
    [$company, $id, $job, $customer] = quoteOpeningScene();
    [$other, $otherId, $otherJob, $otherCustomer] = quoteOpeningScene();
    $sameCompanyJob = Jobs::create($company, $customer);
    $token = app(PortalLinks::class)->issue(Rules::tradesman($other), $otherJob, $otherCustomer);
    $emptyJobToken = app(PortalLinks::class)->issue(Rules::tradesman($company), $sameCompanyJob, $customer);

    $this->get("/p/{$emptyJobToken}")->assertOk();
    expect(quoteOpenings($company, $id))->toBe([]);
    $this->get("/p/{$token}")->assertOk();

    expect(quoteOpenings($other, $otherId))->toHaveCount(1)->and(quoteOpenings($company, $id))->toBe([]);
});
