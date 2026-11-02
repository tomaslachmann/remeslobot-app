<?php

use App\Support\Tenancy\SharedTable;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('sdílenou tabulku zamkne pro zápis aplikace i na zadaném spojení migrace', function () {
    $owner = Schema::connection('pgsql_owner');
    $owner->create('test_sdilena', function (Blueprint $table) {
        $table->string('kod')->primary();
    });

    try {
        SharedTable::readOnlyForApp('test_sdilena', 'pgsql_owner');

        expect(DB::table('test_sdilena')->count())->toBe(0)
            ->and(fn () => DB::table('test_sdilena')->insert(['kod' => 'x']))->toThrow(QueryException::class, 'permission denied');
    } finally {
        $owner->drop('test_sdilena');
    }
});
