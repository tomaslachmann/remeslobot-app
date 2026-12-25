<?php

use App\Domain\Actions\Actor;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Actions\WithdrawQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Quote;
use App\Domain\Units\Unit;
use App\Domain\Users\AccessTokens;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Jobs;
use Tests\Support\Quotes;
use Tests\Support\Users\SignIns;

/*
 * Šev 1 (#293): detail zakázky nese `money` do hlavičky (návrh 25b: „Nabídka 12 546 Kč“, „Zaplaceno 0 Kč“).
 *
 * | Situace | `money` |
 * |---|---|
 * | nic, nebo jen koncept nabídky a faktury | nabídka `null`, zaplaceno 0 |
 * | odeslaná nabídka 7 000 Kč a nad ní neodeslaná úprava | 700 000, `sent` |
 * | po odeslání druhé nabídky (vícepráce) 1 234,56 Kč, žádná přijatá | druhá nabídka |
 * | druhá nabídka stažená nebo odmítnutá, žádná přijatá | pořád druhá, `withdrawn` / `declined` |
 * | jedna přijatá 7 000 Kč | 700 000, `accepted` |
 * | přijatá 7 000 Kč a přijatá vícepráce 1 234,56 Kč | součet 823 456, `accepted`, adresa vícepráce |
 * | přijatá 7 000 Kč a vícepráce jen odeslaná | 700 000, `accepted`, adresa přijaté |
 * | přijatá 7 000 Kč a vícepráce odmítnutá nebo stažená | 700 000, `accepted`, adresa přijaté |
 * | přijatá nabídka po datu platnosti | pořád `accepted` |
 * | přijatá nabídka má dvě odeslané verze, 7 000 Kč a 8 000 Kč | 800 000, jednou |
 * | některá z přijatých nemá částku | částka `null`, `accepted` |
 * | poslední den platnosti 5. 12., 22:30 UTC / 23:30 UTC | `sent` / `lapsed` (v Praze už 6. 12.) |
 * | dvě faktury: na jednu 1 000 Kč a 500,50 Kč, na druhou celá 1 200 Kč, stornovaná 300 Kč | zaplaceno 270 050 |
 * | dobropis k zaplacené faktuře | zaplaceno se nemění |
 * | platba faktury jiné zakázky nebo faktury bez zakázky | nepočítá se |
 * | člen firmy | `null` |
 * | Bára (`get_record`) | `money` nedostane |
 * | výpis zakázek a kapitola člověka (#1526) | stejné `money` jako detail; členovi `null`, Báře v řádku nic; dotazů nepřibývá |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-11-10 09:00:00');
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    $this->tradesman = Actor::tradesman($this->company, $this->user->id);
    $this->job = DocumentDrafts::job($this->firm);
    $this->content = fn (int $price) => new QuoteContent([new QuoteLine('Práce', '1.000', Unit::Hour, $price, 'non_payer', null, 'said')], 'net', '2026-11-05', '2026-12-05');
    $this->quote = function (int $price): string {
        $id = CompanyActions::run($this->firm, new CreateQuote($this->job, ($this->content)($price)))->data['quote_id'];
        expect(Quotes::run($this->firm, SendQuote::direct($id, 1))->ok())->toBeTrue();

        return $id;
    };
    $this->issue = function (int $payable, ?string $job = null): string {
        $id = DocumentDrafts::create($this->firm, job: $job ?? $this->job);
        expect(CompanyActions::run($this->firm, new IssueDocumentContent($id, lumpSum: $payable))->ok())->toBeTrue();

        return $id;
    };
    $this->pay = function (string $invoice, ?int $amount): string {
        $result = CompanyActions::run($this->firm, new RecordManualPayment($invoice, $amount), actor: $this->tradesman);
        expect($result->ok())->toBeTrue((string) $result->reason);

        return (string) $result->data['payment_id'];
    };
    $this->detail = fn (?string $token = null, ?string $company = null) => $this->withToken($token ?? $this->token)
        ->getJson('/api/companies/'.($company ?? $this->company)."/drawer/records/jobs/{$this->job}");
    $this->money = function (): array {
        $read = ($this->detail)()->assertOk();
        ApiContract::matches($read, 'GET', '/companies/{company}/drawer/records/jobs/{job}');

        return $read->json('money');
    };
    // Peníze podle ID zakázky z výpisu zakázek a z kapitol jejího zákazníka (#1526).
    $this->overview = function (string $token): array {
        $records = "/api/companies/{$this->company}/drawer/records";
        $list = $this->withToken($token)->getJson("{$records}?kind=jobs")->assertOk();
        ApiContract::matches($list, 'GET', '/companies/{company}/drawer/records');
        $person = $this->withToken($token)->getJson("{$records}/people/".Jobs::load($this->firm, $this->job)->customer_person_id)->assertOk();
        ApiContract::matches($person, 'GET', '/companies/{company}/drawer/records/people/{person}');
        $byJob = fn (array $items, string $key) => collect($items)->mapWithKeys(fn (array $item) => [substr($item['address'], 5) => data_get($item, $key)])->all();

        return [$byJob($list->json('items'), 'job.money'), $byJob($person->json('jobs'), 'money')];
    };
});

it('bez odeslané nabídky a bez plateb: nabídka null a zaplaceno nula, koncepty se nepočítají', function () {
    CompanyActions::run($this->firm, new CreateQuote($this->job, ($this->content)(700000)));
    DocumentDrafts::create($this->firm, job: $this->job);

    expect(($this->money)())->toBe(['currency' => 'CZK', 'quote' => null, 'paid_hellers' => 0]);
});

it('nabídka je poslední odeslaná verze, ne rozpracovaná úprava; po odeslání druhé nabídky ta druhá', function () {
    $first = ($this->quote)(700000);
    expect(CompanyActions::run($this->firm, new EditQuote($first, 2, ($this->content)(900000)))->ok())->toBeTrue()
        ->and(($this->money)()['quote'])->toBe(['address' => "quotes/{$first}", 'payable_hellers' => 700000, 'state' => 'sent']);

    $this->travelTo('2026-11-11 09:00:00');
    $second = ($this->quote)(123456);
    expect(($this->money)()['quote'])->toBe(['address' => "quotes/{$second}", 'payable_hellers' => 123456, 'state' => 'sent']);
});

it('naposledy založená nabídka se ukáže i stažená nebo odmítnutá, starší odeslaná ji nenahradí', function () {
    ($this->quote)(700000);
    $this->travelTo('2026-11-11 09:00:00');
    $second = ($this->quote)(123456);

    expect(Quotes::run($this->firm, new WithdrawQuote($second, 2))->ok())->toBeTrue()
        ->and(($this->money)()['quote'])->toBe(['address' => "quotes/{$second}", 'payable_hellers' => 123456, 'state' => 'withdrawn']);

    Quotes::setState($this->firm, $second, Quote::DECLINED);
    expect(($this->money)()['quote'])->toBe(['address' => "quotes/{$second}", 'payable_hellers' => 123456, 'state' => 'declined']);
});

it('jedna přijatá nabídka: její částka a stav accepted, i po datu platnosti', function () {
    $first = ($this->quote)(700000);
    Quotes::setState($this->firm, $first, Quote::ACCEPTED);
    expect(($this->money)()['quote'])->toBe(['address' => "quotes/{$first}", 'payable_hellers' => 700000, 'state' => 'accepted']);

    $this->travelTo('2026-12-20 09:00:00');
    expect(($this->money)()['quote'])->toBe(['address' => "quotes/{$first}", 'payable_hellers' => 700000, 'state' => 'accepted']);
});

it('přijatá nabídka a přijatá vícepráce: součet obou, stav accepted', function () {
    $first = ($this->quote)(700000);
    $this->travelTo('2026-11-11 09:00:00');
    $second = ($this->quote)(123456);
    Quotes::setState($this->firm, $first, Quote::ACCEPTED);
    Quotes::setState($this->firm, $second, Quote::ACCEPTED);

    expect(($this->money)()['quote'])->toBe(['address' => "quotes/{$second}", 'payable_hellers' => 823456, 'state' => 'accepted']);
});

it('přijatá nabídka a vícepráce jen odeslaná, odmítnutá nebo stažená: zůstává přijatá částka, vícepráce se nepočítá', function (?string $state) {
    $first = ($this->quote)(700000);
    Quotes::setState($this->firm, $first, Quote::ACCEPTED);
    $this->travelTo('2026-11-11 09:00:00');
    $second = ($this->quote)(123456);
    if ($state !== null) {
        Quotes::setState($this->firm, $second, $state);
    }

    expect(($this->money)()['quote'])->toBe(['address' => "quotes/{$first}", 'payable_hellers' => 700000, 'state' => 'accepted']);
})->with([
    'vícepráce odeslaná' => [null],
    'vícepráce odmítnutá' => [Quote::DECLINED],
    'vícepráce stažená' => [Quote::WITHDRAWN],
]);

it('přijatá nabídka se dvěma odeslanými verzemi se počítá jednou, částkou verze, kterou zákazník přijal', function () {
    $first = ($this->quote)(700000);
    expect(CompanyActions::run($this->firm, new EditQuote($first, 2, ($this->content)(800000)))->ok())->toBeTrue()
        ->and(Quotes::run($this->firm, SendQuote::direct($first, 3))->ok())->toBeTrue();
    Quotes::setState($this->firm, $first, Quote::ACCEPTED);

    expect(($this->money)()['quote'])->toBe(['address' => "quotes/{$first}", 'payable_hellers' => 800000, 'state' => 'accepted']);
});

it('koncept další nabídky součet přijatých nemění', function () {
    $first = ($this->quote)(700000);
    Quotes::setState($this->firm, $first, Quote::ACCEPTED);
    CompanyActions::run($this->firm, new CreateQuote($this->job, ($this->content)(900000)));

    expect(($this->money)()['quote'])->toBe(['address' => "quotes/{$first}", 'payable_hellers' => 700000, 'state' => 'accepted']);
});

it('když některá z přijatých nabídek částku nemá, součet se neukáže neúplný', function () {
    $first = ($this->quote)(700000);
    $this->travelTo('2026-11-11 09:00:00');
    $second = ($this->quote)(123456);
    Quotes::setState($this->firm, $first, Quote::ACCEPTED);
    Quotes::setState($this->firm, $second, Quote::ACCEPTED);
    // Odeslaná verze je neměnná a akce ji bez částky nevydá; test ji o částku připraví mimo spouště.
    DB::connection(Connections::OWNER)->transaction(function ($owner) use ($first) {
        $owner->statement('set local session_replication_role = replica');
        $owner->statement("update quote_revisions set totals = totals - 'payable' where quote_id = ?", [$first]);
    });

    expect(($this->money)()['quote'])->toBe(['address' => "quotes/{$second}", 'payable_hellers' => null, 'state' => 'accepted']);
});

it('platnost nabídky končí dnem firmy, ne dnem UTC', function () {
    ($this->quote)(700000);

    $this->travelTo('2026-12-05 22:30:00');
    expect(($this->money)()['quote']['state'])->toBe('sent');

    $this->travelTo('2026-12-05 23:30:00');
    expect(($this->money)()['quote']['state'])->toBe('lapsed');
});

it('zaplaceno sečte částečné i celé platby všech faktur zakázky, stornovanou ne a dobropis ho nemění', function () {
    $a = ($this->issue)(237500);
    $b = ($this->issue)(120000);
    ($this->pay)($a, 100000);
    ($this->pay)($a, 50050);
    ($this->pay)($b, null);
    $reversed = ($this->pay)($a, 30000);
    expect(($this->money)()['paid_hellers'])->toBe(300050)
        ->and(CompanyActions::run($this->firm, new ReversePayment($reversed), actor: $this->tradesman)->ok())->toBeTrue()
        ->and(($this->money)()['paid_hellers'])->toBe(270050);

    expect(CreditNotes::issue($this->firm, $b, [CreditNotes::amount(1, 20000)], -20000)->ok())->toBeTrue()
        ->and(($this->money)()['paid_hellers'])->toBe(270050);
});

it('platba faktury jiné zakázky ani faktury bez zakázky se do zakázky nepočítá', function () {
    $customer = Jobs::load($this->firm, $this->job)->customer_person_id;
    ($this->pay)(($this->issue)(10000), null);
    ($this->pay)(($this->issue)(20000, Jobs::create($this->firm, $customer, 'Dveře')), null);
    $loose = ($this->issue)(40000);
    ($this->pay)($loose, null);
    PersonDocuments::move($this->firm, $loose, $customer);

    expect(($this->money)()['paid_hellers'])->toBe(10000);
});

it('člen firmy peníze nevidí a jiná firma dostane 404', function () {
    ($this->quote)(700000);
    $memberToken = SignIns::newUser($this);
    Companies::addMember($this->firm, (new User)->forceFill(['id' => (string) app(AccessTokens::class)->userId($memberToken)]), 'member');
    $other = CompanyDetailsApi::owner($this);

    $read = ($this->detail)($memberToken)->assertOk();
    ApiContract::matches($read, 'GET', '/companies/{company}/drawer/records/jobs/{job}');
    expect($read->json('money'))->toBeNull()
        ->and($read->json('address'))->toBe("jobs/{$this->job}");
    ($this->detail)($other['token'], $other['company'])->assertNotFound();
});

it('čtení zakázky pro Báru se nemění: money v něm není', function () {
    $record = CompanyContext::run($this->company, fn () => app(RecordKinds::class)->read((new RecordAddress(JobsRecordKind::NAME, $this->job))->toString(), $this->tradesman));

    expect($record)->toHaveKey('title')->not->toHaveKey('money');
});

it('výpis zakázek i kapitola člověka nesou tytéž peníze jako detail zakázky', function () {
    $first = ($this->quote)(700000);
    Quotes::setState($this->firm, $first, Quote::ACCEPTED);
    $this->travelTo('2026-11-11 09:00:00');
    Quotes::setState($this->firm, ($this->quote)(123456), Quote::ACCEPTED);
    ($this->pay)(($this->issue)(237500), 100000);
    $detail = ($this->money)();
    expect($detail['quote']['payable_hellers'])->toBe(823456)->and($detail['paid_hellers'])->toBe(100000);

    [$list, $person] = ($this->overview)($this->token);
    expect($list[$this->job])->toBe($detail)
        ->and($person[$this->job])->toBe($detail);
});

it('každá zakázka výpisu i kapitoly má vlastní peníze: bez přijaté poslední odeslaná, bez nabídky null', function () {
    $customer = Jobs::load($this->firm, $this->job)->customer_person_id;
    ($this->quote)(700000);
    $this->travelTo('2026-11-11 09:00:00');
    $second = ($this->quote)(123456);
    $doors = Jobs::create($this->firm, $customer, 'Dveře');
    ($this->pay)(($this->issue)(20000, $doors), null);

    foreach (($this->overview)($this->token) as $money) {
        expect($money[$this->job])->toBe(['currency' => 'CZK', 'quote' => ['address' => "quotes/{$second}", 'payable_hellers' => 123456, 'state' => 'sent'], 'paid_hellers' => 0])
            ->and($money[$doors])->toBe(['currency' => 'CZK', 'quote' => null, 'paid_hellers' => 20000]);
    }
});

it('počet dotazů výpisu ani kapitol neroste s počtem zakázek', function () {
    $customer = Jobs::load($this->firm, $this->job)->customer_person_id;
    Quotes::setState($this->firm, ($this->quote)(700000), Quote::ACCEPTED);
    $queries = function (string $path): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/records{$path}")->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    // Každá zakázka má zaplacenou fakturu, ať počet dotazů hlídá i větev „zaplaceno“.
    $paid = fn (string $job) => ($this->pay)(($this->issue)(10000, $job), null);
    $add = function (string $title) use ($customer, $paid): string {
        $job = Jobs::create($this->firm, $customer, $title);
        $quote = CompanyActions::run($this->firm, new CreateQuote($job, ($this->content)(10000)))->data['quote_id'];
        expect(Quotes::run($this->firm, SendQuote::direct($quote, 1))->ok())->toBeTrue();
        $paid($job);

        return $quote;
    };
    $paid($this->job);
    $add('Dveře');
    $paths = ['?kind=jobs', "/people/{$customer}"];
    $queries($paths[0]);
    $before = array_map($queries, $paths);
    $add('Okna');
    Quotes::setState($this->firm, $add('Schody'), Quote::ACCEPTED);

    expect(array_map($queries, $paths))->toBe($before);
});

it('člen firmy nedostane peníze ani ve výpisu, ani v kapitole; Bára je v řádku nemá', function () {
    ($this->quote)(700000);
    $memberToken = SignIns::newUser($this);
    Companies::addMember($this->firm, (new User)->forceFill(['id' => (string) app(AccessTokens::class)->userId($memberToken)]), 'member');

    foreach (($this->overview)($memberToken) as $money) {
        expect($money)->toBe([$this->job => null]);
    }
    [$shown, $model] = CompanyContext::run($this->company, function () {
        $row = app(RecordKinds::class)->row((new RecordAddress(JobsRecordKind::NAME, $this->job))->toString(), $this->tradesman);

        return [$row?->toArray(), $row?->forModel()];
    });
    expect($shown['job']['money']['quote']['payable'])->toBe(700000)
        ->and($model['job'])->not->toHaveKey('money');
});

it('peníze řádku se čtou, až si je vezme aplikace; záznam zakázky čte přijaté nabídky jednou pro Báru a detail k tomu jednou své peníze', function () {
    ($this->quote)(700000);
    $readsOfAccepted = function (Closure $read): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $read();
        DB::disableQueryLog();

        return count(array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'accepted_revision_id')));
    };
    $address = (new RecordAddress(JobsRecordKind::NAME, $this->job))->toString();
    $row = fn () => CompanyContext::run($this->company, fn () => app(RecordKinds::class)->row($address, $this->tradesman));

    expect($readsOfAccepted(fn () => $row()?->forModel()))->toBe(0)
        ->and($readsOfAccepted(fn () => CompanyContext::run($this->company, fn () => app(RecordKinds::class)->read($address, $this->tradesman))))->toBe(1)
        ->and($readsOfAccepted(fn () => CompanyContext::run($this->company, fn () => app(RecordKinds::class)->row($address, $this->tradesman)?->toArray())))->toBe(1)
        ->and($readsOfAccepted(fn () => ($this->detail)()->assertOk()))->toBe(2);
});
