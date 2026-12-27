<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\PriceList\Uses\PriceListUses;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Actions\InsertRow;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Quotes;

/*
 * Šuplík Ceník: „použito N×“ u položky (#1553, story #524 UC-7) a původ ceny pro štítek „z fotky“ (#63). Řádek položky nese pro aplikaci v `price_list_item.uses`,
 * v kolika odeslaných nabídkách a vystavených dokladech firmy položka je; koncepty a dobropisy se nepočítají.
 * Počty pro celou stránku jedním dotazem. Tabulka chování z ticketu:
 * - položka ve 3 nabídkách a 1 faktuře: „použito 4×“;
 * - položka nikde: bez údaje (aplikace nulu neukáže);
 * - stránka 50 položek: jeden dotaz na počty, ne 50.
 */

beforeEach(function () {
    $this->travelTo('2026-11-02 09:00:00');
    ['token' => $this->token, 'company' => $this->company] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    PriceList::acceptSignatures();
});

/** Výpis přihrádky Ceník přihlášeného řemeslníka. */
function priceListUsesPage(mixed $test): TestResponse
{
    return $test->withToken($test->token)->getJson("/api/companies/{$test->company}/drawer/records?kind=price_list");
}

/** Obsah nabídky s jednou položkou z ceníku `$item`. */
function priceListUsesContent(string $item): QuoteContent
{
    return new QuoteContent([new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 35000, 'non_payer', null, QuoteLine::FROM_PRICE_LIST, $item)], 'net', '2026-11-05');
}

/** Nabídka u nové zakázky s jednou položkou z ceníku `$item`; odeslaná, nebo jen koncept. Vrátí ID nabídky. */
function priceListUsesQuote(Company $company, string $item, string $phone, bool $sent = true): string
{
    $job = Jobs::create($company, People::create($company, 'Jan Novák', $phone));
    $quote = CompanyActions::run($company, new CreateQuote($job, priceListUsesContent($item)))->data['quote_id'];
    if ($sent) {
        expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    }

    return $quote;
}

/** Vystavená faktura s položkou ceníku `$item`, s `$lines` řádky téže položky; vrátí ID faktury. */
function priceListUsesInvoice(Company $company, string $item, int $lines = 1): string
{
    $result = Issuing::issue($company, array_fill(0, $lines, Issuing::listedRow($item)));
    expect($result->ok())->toBeTrue($result->reason ?? '');

    return $result->data['document_id'];
}

/** Řádky stránky Ceníku podle adresy, jak je dává registr druhů. */
function priceListUsesRows(Company $company, callable $read): array
{
    return CompanyContext::run($company->id, function () use ($company, $read) {
        $kinds = app(RecordKinds::class);
        $rows = $read($kinds, Actor::tradesman($company->id, PriceList::member($company)));

        return array_combine(array_map(fn (RecordRow $row) => $row->address->id, $rows), $rows);
    });
}

it('položka ve 3 nabídkách a 1 faktuře je „použito 4×“; koncepty, dobropis, další verze ani další řádek se nepřičtou', function () {
    $vinyl = PriceList::confirmedItem($this->firm);
    $this->travel(1)->days();
    $strips = PriceList::confirmedItem($this->firm, 'Lišty', 12000);
    $quotes = array_map(fn (string $phone) => priceListUsesQuote($this->firm, $vinyl, $phone), ['777123451', '777123452', '777123453']);
    // Druhá odeslaná verze téže nabídky je pořád jedna nabídka.
    expect(Quotes::run($this->firm, new EditQuote($quotes[0], 2, priceListUsesContent($vinyl)))->ok())->toBeTrue()
        ->and(Quotes::run($this->firm, SendQuote::direct($quotes[0], 3))->ok())->toBeTrue();
    priceListUsesQuote($this->firm, $vinyl, '777123454', sent: false);
    // Faktura s položkou na dvou řádcích je jeden doklad.
    $invoice = priceListUsesInvoice($this->firm, $vinyl, lines: 2);
    Issuing::draft($this->firm, [Issuing::listedRow($vinyl)]);
    $credit = CreditNotes::issue($this->firm, $invoice, [CreditNotes::quantity(1, '1')], -35000);

    $response = priceListUsesPage($this)->assertOk();

    expect($credit->ok())->toBeTrue($credit->reason ?? '')
        ->and($response->json('items.*.address'))->toBe(["price_list/{$strips}", "price_list/{$vinyl}"])
        ->and($response->json('items.1.price_list_item'))->toBe(['uses' => 4, 'origin' => 'dictation'])
        ->and($response->json('items.0.price_list_item'))->toBe(['uses' => 0, 'origin' => 'dictation']);
    ApiContract::matches($response, 'GET', '/companies/{company}/drawer/records');
});

it('celá položka dál nese jen nabídky v quotes_count a model v řádku hledání počet použití nedostane', function () {
    $vinyl = PriceList::confirmedItem($this->firm);
    priceListUsesQuote($this->firm, $vinyl, '777123451');
    priceListUsesInvoice($this->firm, $vinyl);

    [$row, $item] = CompanyContext::run($this->company, function () use ($vinyl) {
        $kinds = app(RecordKinds::class);
        $actor = Actor::tradesman($this->company, PriceList::member($this->firm));

        return [$kinds->search(new TextQuery('vinyl'), $kinds->query('price_list'), $actor)->items[0], $kinds->read("price_list/{$vinyl}", $actor)];
    });

    expect($row->toArray()['price_list_item'])->toBe(['uses' => 2, 'origin' => 'dictation'])
        ->and($row->forModel())->not->toHaveKey('price_list_item')
        ->and($item['quotes_count'] ?? null)->toBe(1);
});

it('řádek nese aplikaci, odkud je cena položky (#63): u položky z fotky „photo“', function () {
    $row = PriceList::row($this->company, ['origin' => 'photo', 'state' => 'confirmed']);
    PriceList::run($this->firm, new InsertRow('price_list_items', [$row]));

    $response = priceListUsesPage($this)->assertOk();

    expect($response->json('items.0.price_list_item'))->toBe(['uses' => 0, 'origin' => 'photo']);
    ApiContract::matches($response, 'GET', '/companies/{company}/drawer/records');
});

it('stránka 50 položek dostane počty jedním dotazem, ne 50', function () {
    $rows = array_map(fn (int $i) => PriceList::row($this->company, ['name' => "Položka {$i}", 'unit' => 'square_metre', 'state' => 'confirmed', 'created_at' => now()->addMinutes($i)]), range(1, 50));
    PriceList::run($this->firm, new InsertRow('price_list_items', $rows));
    $used = $rows[49]['id'];
    priceListUsesQuote($this->firm, $used, '777123451');
    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries += str_contains($query->sql, 'quote_lines') || str_contains($query->sql, 'document_lines') ? 1 : 0;
    });

    $page = priceListUsesRows($this->firm, fn (RecordKinds $kinds, Actor $actor) => $kinds->list($kinds->query('price_list', limit: 50), $actor)->items);

    expect($page)->toHaveCount(50)
        ->and($queries)->toBe(1)
        ->and($page[$used]->toArray()['price_list_item'])->toBe(['uses' => 1, 'origin' => 'manual'])
        ->and(array_sum(array_map(fn (RecordRow $row) => $row->toArray()['price_list_item']['uses'], $page)))->toBe(1);
});

it('použití v dokladech a nabídkách cizí firmy se nezapočítá ani nejde přečíst přes ID její položky', function () {
    $mine = PriceList::confirmedItem($this->firm);
    $foreign = Companies::create('Novák instalace');
    $theirs = PriceList::confirmedItem($foreign);
    priceListUsesQuote($foreign, $theirs, '777123451');
    priceListUsesInvoice($foreign, $theirs);

    $foreignRows = priceListUsesRows($foreign, fn (RecordKinds $kinds, Actor $actor) => $kinds->list($kinds->query('price_list'), $actor)->items);
    $peek = CompanyContext::run($this->company, fn () => PriceListUses::of([$theirs, $mine]));

    expect(priceListUsesPage($this)->assertOk()->json('items'))->toHaveCount(1)
        ->and(priceListUsesPage($this)->json('items.0.price_list_item'))->toBe(['uses' => 0, 'origin' => 'dictation'])
        ->and($foreignRows[$theirs]->toArray()['price_list_item'])->toBe(['uses' => 2, 'origin' => 'dictation'])
        ->and($peek)->toBe([]);
});
