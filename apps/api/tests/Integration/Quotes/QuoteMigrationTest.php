<?php

use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Quote;
use App\Domain\Units\Unit;
use Tests\Support\CheckConstraints;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Database\OwnerMigration;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;

uses(CleanDatabase::class);

const QUOTES_MIGRATION = '2026_12_28_000000_create_quotes';

it('migrace nabídky se nasadí nad existující firmou a zakázkou bez změny jejich dat', function () {
    $company = Companies::create('Hájek');
    $job = Jobs::create($company, People::create($company, 'Jan Novák', '777123456'));
    $before = Jobs::load($company, $job)->toArray();
    // Odstraní jen prázdné nové tabulky, pak nasadí tutéž dopřednou migraci na naplněný model.
    OwnerMigration::down(QUOTES_MIGRATION);
    OwnerMigration::up(QUOTES_MIGRATION);

    $quote = CompanyActions::run($company, new CreateQuote($job, Quotes::content()));

    expect($quote->ok())->toBeTrue()
        ->and(Jobs::load($company, $job)->toArray())->toBe($before)
        ->and(Quotes::revision($company, $quote->data['quote_id'])->revision_no)->toBe(1);
});

it('výčty v CHECKech nabídky se shodují s kódem', function () {
    expect(CheckConstraints::values('quotes_state_check'))->toBe(Quote::STATES)
        ->and(CheckConstraints::values('quote_lines_origin_check'))->toBe(QuoteLine::ORIGINS)
        ->and(CheckConstraints::values('quote_lines_unit_check'))->toEqualCanonicalizing(Unit::values());
});
