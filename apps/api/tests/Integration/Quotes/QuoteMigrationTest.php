<?php

use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Quote;
use App\Domain\Units\Unit;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CheckConstraints;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Database\OwnerMigration;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Quotes;

uses(CleanDatabase::class);

const QUOTES_MIGRATION = '2026_12_28_000000_create_quotes';

const QUOTE_LINE_ITEM_MIGRATION = '2026_12_29_000000_add_price_list_item_to_quote_lines';

it('migrace nabídky se nasadí nad existující firmou a zakázkou bez změny jejich dat', function () {
    $company = Companies::create('Hájek');
    $job = Jobs::create($company, People::create($company, 'Jan Novák', '777123456'));
    $before = Jobs::load($company, $job)->toArray();
    // Odstraní jen prázdné nové tabulky (i s pozdějšími migracemi, které na ně staví), pak nasadí tytéž
    // dopředné migrace na naplněný model.
    OwnerMigration::rollbackFrom(QUOTES_MIGRATION);
    OwnerMigration::restore();

    $quote = CompanyActions::run($company, new CreateQuote($job, Quotes::content()));

    expect($quote->ok())->toBeTrue()
        ->and(Jobs::load($company, $job)->toArray())->toBe($before)
        ->and(Quotes::revision($company, $quote->data['quote_id'])->revision_no)->toBe(1);
});

it('odkaz položky nabídky na ceník jde vrátit a znovu nasadit', function () {
    $company = Companies::create('Hájek');
    OwnerMigration::rollbackFrom(QUOTE_LINE_ITEM_MIGRATION);
    $without = Schema::connection(Connections::OWNER)->hasColumn('quote_lines', 'price_list_item_id');
    OwnerMigration::restore();
    $item = PriceList::item($company);

    $quote = CompanyActions::run($company, new CreateQuote(Jobs::create($company, People::create($company, 'Jan Novák', '777123456')), new QuoteContent([
        new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 35000, 'non_payer', null, QuoteLine::FROM_PRICE_LIST, $item),
    ], 'net', '2026-11-05')));

    expect($without)->toBeFalse()->and($quote->ok())->toBeTrue()
        ->and(Quotes::lines($company, $quote->data['quote_id'])[0]['price_list_item_id'])->toBe($item);
});

it('výčty v CHECKech nabídky se shodují s kódem', function () {
    expect(CheckConstraints::values('quotes_state_check'))->toBe(Quote::STATES)
        ->and(CheckConstraints::values('quote_lines_origin_check'))->toBe(QuoteLine::ORIGINS)
        ->and(CheckConstraints::values('quote_lines_unit_check'))->toEqualCanonicalizing(Unit::values());
});
