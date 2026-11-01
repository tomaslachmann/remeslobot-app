<?php

use Illuminate\Support\Facades\DB;

it('odpoví na health check', function () {
    $this->getJson('/api/health')->assertOk()->assertJson(['status' => 'ok']);
});

it('běží proti PostgreSQL', function () {
    expect(DB::connection()->getDriverName())->toBe('pgsql')
        ->and(DB::scalar('select 1'))->toBe(1);
});
