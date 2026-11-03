<?php

use App\Support\Tenancy\Connections;
use Tests\Support\Database\ParallelDatabase;

/** Všechna čtyři spojení míří na `$database` (jen konfigurace; živá spojení testu se nemění). */
function pointConnectionsAt(string $database): void
{
    foreach ([Connections::APP, Connections::LOG, Connections::OWNER, Connections::RETENTION] as $connection) {
        config(["database.connections.{$connection}.database" => $database, "database.connections.{$connection}.url" => null]);
    }
}

it('pojistka paralelního běhu vrátí databázi procesu, jen když na ni míří všechna spojení', function () {
    pointConnectionsAt('remeslobot_3_test');

    expect(ParallelDatabase::verify('remeslobot_test', '3'))->toBe('remeslobot_3_test');
});

it('pojistka paralelního běhu odmítne mazat, když spojení míří jinam', function (Closure $configure, string $source, string $connection) {
    pointConnectionsAt('remeslobot_3_test');
    $configure();

    expect(fn () => ParallelDatabase::verify($source, '3'))
        ->toThrow(RuntimeException::class, "Paralelní běh testů smí mazat jen databázi procesu remeslobot_3_test, spojení {$connection}");
})->with([
    'vlastník přes DB_OWNER_URL na vývojovou databázi' => [
        fn () => config(['database.connections.'.Connections::OWNER.'.url' => 'pgsql://remeslobot:remeslobot@postgres:5432/remeslobot']),
        'remeslobot_test', Connections::OWNER,
    ],
    'retence na testovací databázi sériového běhu' => [
        fn () => config(['database.connections.'.Connections::RETENTION.'.database' => 'remeslobot_test']),
        'remeslobot_test', Connections::RETENTION,
    ],
    'zdroj není testovací databáze' => [fn () => null, 'remeslobot', Connections::APP],
]);
