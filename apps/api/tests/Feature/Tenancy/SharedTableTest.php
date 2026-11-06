<?php

use App\Support\Tenancy\Connections;
use App\Support\Tenancy\SharedTable;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('sdílenou tabulku zamkne pro zápis aplikace i na zadaném spojení migrace', function () {
    $owner = Schema::connection(Connections::OWNER);
    $owner->create('test_shared', function (Blueprint $table) {
        $table->string('code')->primary();
    });

    try {
        SharedTable::readOnlyForApp('test_shared', Connections::OWNER);

        expect(DB::table('test_shared')->count())->toBe(0)
            ->and(fn () => DB::table('test_shared')->insert(['code' => 'x']))->toThrow(QueryException::class, 'permission denied');
    } finally {
        $owner->drop('test_shared');
    }
});

it('sdílenou tabulku odmítne zamknout pod aplikační rolí a řekne proč', function () {
    expect(fn () => SharedTable::readOnlyForApp('holidays', Connections::APP))
        ->toThrow(LogicException::class, '--database='.Connections::OWNER);
});
