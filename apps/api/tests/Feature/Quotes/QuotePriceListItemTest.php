<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Quotes;

/*
 * Položka nabídky z ceníku nese ID položky ceníku (#1295, rozhodnutí orchestrátora 21. 11. 2026 „1A“):
 * jen u původu `price_list` nebo řečené ceny (#1224, #1528) a jen téže firmy. Položka ceníku pak řekne,
 * v kolika nabídkách s odeslanou verzí je; počítá se dotazem.
 */

/** Obsah s jednou položkou z ceníku `$item` (nebo s jiným původem). */
function itemContent(?string $item, string $origin = QuoteLine::FROM_PRICE_LIST): QuoteContent
{
    return new QuoteContent([new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 35000, 'non_payer', null, $origin, $item)], 'net', '2026-11-05');
}

/** Nová nabídka nové zakázky s položkou `$item`; vrátí ID nabídky. */
function itemQuote(mixed $company, string $item, string $phone): string
{
    $job = Jobs::create($company, People::create($company, 'Jan Novák', $phone));

    return CompanyActions::run($company, new CreateQuote($job, itemContent($item)))->data['quote_id'];
}

/** `quotes_count` celé položky ceníku ze Šuplíku. */
function itemUses(mixed $company, string $item): mixed
{
    return CompanyContext::run($company->id, function () use ($company, $item) {
        $actor = Actor::tradesman($company->id, PriceList::member($company));

        return app(RecordKinds::class)->read("price_list/{$item}", $actor)['quotes_count'] ?? null;
    });
}

it('položka ceníku řekne, v kolika nabídkách s odeslanou verzí je; koncept ani další verze téže nabídky se nepřičtou', function () {
    $company = Companies::create('Hájek');
    $item = PriceList::item($company);
    $other = PriceList::item($company, 'Lišty', 12000);
    $first = itemQuote($company, $item, '777123456');
    $second = itemQuote($company, $item, '777123457');
    itemQuote($company, $item, '777123458');
    $before = itemUses($company, $item);
    Quotes::run($company, SendQuote::direct($first, 1));
    Quotes::run($company, new EditQuote($first, 2, itemContent($item)));
    Quotes::run($company, SendQuote::direct($first, 3));
    Quotes::run($company, SendQuote::direct($second, 1));

    expect($before)->toBe(0)
        ->and(itemUses($company, $item))->toBe(2)
        ->and(itemUses($company, $other))->toBe(0)
        ->and(Quotes::lines($company, $first)[0]['price_list_item_id'])->toBe($item);
});

it('totéž ID položky ceníku ve velkých i malých písmenech je jedna položka', function () {
    $company = Companies::create('Hájek');
    $item = PriceList::item($company);
    $line = fn (string $id) => new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 35000, 'non_payer', null, QuoteLine::FROM_PRICE_LIST, $id);
    $job = Jobs::create($company, People::create($company, 'Jan Novák', '777123456'));

    $result = CompanyActions::run($company, new CreateQuote($job, new QuoteContent([$line($item), $line(strtoupper($item))], 'net', '2026-11-05')));
    Quotes::run($company, SendQuote::direct($result->data['quote_id'], 1));

    expect($result->ok())->toBeTrue()->and(itemUses($company, $item))->toBe(1);
});

it('položku ceníku nejde uvést u jiného původu, neplatným ID ani z cizí firmy', function (Closure $item, string $origin, string $code) {
    [$company, $foreign] = Companies::two();
    $job = Jobs::create($company, People::create($company, 'Jan Novák', '777123456'));

    $result = CompanyActions::run($company, new CreateQuote($job, itemContent($item($company, $foreign), $origin)));

    expect($result->outcome)->toBe(Outcome::Rejected)->and($result->data['code'])->toBe($code)
        ->and(CompanyActions::count($company, 'quotes'))->toBe(0);
})->with([
    'jiný původ' => [fn ($company) => PriceList::item($company), 'measurement', 'invalid_quote_line'],
    'neplatné ID' => [fn () => 'vinyl', QuoteLine::FROM_PRICE_LIST, 'invalid_quote_line'],
    'neexistující položka' => [fn () => (string) Str::uuid7(), QuoteLine::FROM_PRICE_LIST, 'unknown_price_list_item'],
    'položka cizí firmy' => [fn ($company, $foreign) => PriceList::item($foreign), QuoteLine::FROM_PRICE_LIST, 'unknown_price_list_item'],
]);

it('databáze drží položku ceníku jen u původu z ceníku nebo řečené ceny a jen ve firmě', function (Closure $sql, string $error) {
    [$company, $foreign] = Companies::two();
    $quote = itemQuote($company, PriceList::item($company), '777123456');
    $revision = Quotes::revision($company, $quote)->id;

    expect(fn () => CompanyActions::run($company, new RunStatement($sql($foreign), [$revision])))->toThrow(QueryException::class, $error);
})->with([
    'jiný původ' => [fn () => "update quote_lines set origin = 'measurement' where revision_id = ?", 'quote_lines_price_list_item_check'],
    'cizí firma' => [fn ($foreign) => "update quote_lines set price_list_item_id = '".PriceList::item($foreign)."' where revision_id = ?", 'foreign key'],
]);
