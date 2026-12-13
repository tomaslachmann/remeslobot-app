<?php

use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Openings\PortalOpenings;
use App\Domain\CustomerPortal\Openings\Quotes\QuoteOpening;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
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
