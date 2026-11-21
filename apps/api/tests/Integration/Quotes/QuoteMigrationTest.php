<?php

use App\Domain\Quotes\Actions\CreateQuote;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;

uses(CleanDatabase::class);

it('migrace nabídky se nasadí nad existující firmou a zakázkou bez změny jejich dat', function () {
    $company = Companies::create('Hájek');
    $job = Jobs::create($company, People::create($company, 'Jan Novák', '777123456'));
    $before = Jobs::load($company, $job)->toArray();
    $migration = require database_path('migrations/2026_12_04_000000_create_quotes.php');
    $connection = DB::getDefaultConnection();
    DB::setDefaultConnection(Connections::OWNER);
    try {
        // Odstraní jen prázdné nové tabulky, pak nasadí tutéž dopřednou migraci na naplněný model.
        $migration->down();
        $migration->up();
    } finally {
        DB::setDefaultConnection($connection);
    }
    $quote = CompanyActions::run($company, new CreateQuote($job, Quotes::content()));
    expect($quote->ok())->toBeTrue()
        ->and(Jobs::load($company, $job)->toArray())->toBe($before)
        ->and(Quotes::revision($company, $quote->data['quote_id'])->revision_no)->toBe(1);
});
