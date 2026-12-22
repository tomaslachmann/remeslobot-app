<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\AddMember;
use App\Domain\Users\AccessTokens;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\Support\ApiContract;
use Tests\Support\Companies;
use Tests\Support\Users\SignIns;

it('firmu vidí jen její aktivní člen; cizí firma i čekající pozvánka jsou 404', function () {
    $token = SignIns::newUser($this);
    $own = $this->withToken($token)->getJson('/api/me')->json('companies.0.id');
    [$foreign, $invited] = Companies::two();
    $userId = app(AccessTokens::class)->userId($token);
    app(Actions::class)->run(Actor::system($invited->id), new AddMember((string) $userId, 'member'));

    $response = $this->withToken($token)->getJson("/api/companies/{$own}");
    $response->assertOk()->assertExactJson(['id' => $own, 'name' => 'Moje firma', 'role' => 'owner', 'timezone' => 'Europe/Prague', 'assistant' => [
        'name' => 'Bára', 'gender' => 'female', 'sample_url' => null,
        'forms' => ['genitive' => 'Báry', 'dative' => 'Báře', 'accusative' => 'Báru', 'instrumental' => 'Bárou', 'possessive_plural' => 'Bářiny'],
    ]]);
    ApiContract::matches($response, 'GET', '/companies/{company}');

    $this->withToken($token)->getJson("/api/companies/{$foreign->id}")->assertNotFound();
    $this->withToken($token)->getJson("/api/companies/{$invited->id}")->assertNotFound();
    $this->withToken($token)->getJson('/api/companies/'.Str::uuid7())->assertNotFound();
    $this->withToken($token)->getJson('/api/me')->assertJsonCount(1, 'companies');
});

it('člen dvou firem vidí obě se svou rolí', function () {
    [$a, $b] = Companies::two();
    $token = SignIns::newUser($this);
    $user = new User;
    $user->id = (string) app(AccessTokens::class)->userId($token);
    Companies::addMember($a, $user, 'member');

    $companies = $this->withToken($token)->getJson('/api/me')->json('companies');

    expect(array_column($companies, 'role', 'id'))->toMatchArray([$a->id => 'member'])
        ->and($companies)->toHaveCount(2)
        ->and(array_column($companies, 'id'))->not->toContain($b->id);
});
