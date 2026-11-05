<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Support\ApiContract;

it('odpoví na health check podle kontraktu', function () {
    $response = $this->getJson('/api/health');

    $response->assertOk()->assertExactJson(['status' => 'ok']);
    ApiContract::matches($response, 'GET', '/health');
});

it('kontrola kontraktu odhalí odpověď jiného tvaru', function () {
    $otherShape = TestResponse::fromBaseResponse(response()->json(['state' => 'ok']));

    expect(fn () => ApiContract::matches($otherShape, 'GET', '/health'))
        ->toThrow(AssertionFailedError::class);
});

it('kontrola kontraktu odhalí pole, které kontrakt nezná', function () {
    $extra = TestResponse::fromBaseResponse(response()->json(['status' => 'ok', 'extra' => 1]));

    expect(fn () => ApiContract::matches($extra, 'GET', '/health'))
        ->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
});

it('běží proti PostgreSQL', function () {
    expect(DB::connection()->getDriverName())->toBe('pgsql')
        ->and(DB::scalar('select 1'))->toBe(1);
});
