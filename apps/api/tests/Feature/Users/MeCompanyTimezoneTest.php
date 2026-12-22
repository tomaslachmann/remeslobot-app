<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use Tests\Support\Actions\SetRawTimezone;
use Tests\Support\Users\SignIns;

/**
 * Pásmo firmy v odpovědi `/me` a u firmy (#686): aplikace v něm ukazuje okamžiky, které chodí v UTC.
 */
it('nová firma posílá v /me i u firmy výchozí pásmo', function () {
    $token = SignIns::newUser($this);
    $company = $this->withToken($token)->getJson('/api/me')->assertOk()->assertJsonPath('companies.0.timezone', 'Europe/Prague')->json('companies.0.id');

    $this->withToken($token)->getJson("/api/companies/{$company}")->assertOk()->assertJsonPath('timezone', 'Europe/Prague');
});

it('firma s jiným pásmem ho posílá v /me i u firmy jako IANA název', function () {
    $token = SignIns::newUser($this);
    $company = $this->withToken($token)->getJson('/api/me')->json('companies.0.id');
    app(Actions::class)->run(Actor::system($company), new SetRawTimezone('Pacific/Auckland'));

    $this->withToken($token)->getJson('/api/me')->assertOk()->assertJsonPath('companies.0.timezone', 'Pacific/Auckland');
    $this->withToken($token)->getJson("/api/companies/{$company}")->assertOk()->assertJsonPath('timezone', 'Pacific/Auckland');
});
