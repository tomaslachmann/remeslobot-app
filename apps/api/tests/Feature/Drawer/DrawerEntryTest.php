<?php

use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Sections\Sections;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Conversations;

/*
 * Šev 1 (#287): vstup do šuplíku. Přihrádek je devět v pevném pořadí, které se nikdy samo nemění
 * (vize 5.7, návrh 33), a poslední dny jsou každý jeden řádek (návrh 10a). Den určuje pásmo firmy
 * a věc je záznam, který nenapsal řemeslník sám (#220).
 */

const DRAWER_SECTIONS = ['people', 'jobs', 'documents', 'money', 'days', 'notebook', 'price_list', 'agreements', 'step_log'];

beforeEach(function () {
    ['token' => $this->token, 'company' => $this->company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
});

/** Vstup do šuplíku přihlášeného řemeslníka. */
function drawerEntry(mixed $test): TestResponse
{
    return $test->withToken($test->token)->getJson("/api/companies/{$test->company}/drawer")->assertOk();
}

it('přihrádek je devět a jejich pořadí se nemění, ať se v šuplíku děje cokoli', function () {
    $this->travelTo('2026-11-05 09:00:00');
    $empty = drawerEntry($this);

    Conversations::assistantTexts(Companies::find($this->company), $this->userId, 5);
    $this->travelTo('2026-11-06 09:00:00');
    Conversations::assistantTexts(Companies::find($this->company), $this->userId, 2);
    $busy = drawerEntry($this);

    expect($empty->json('sections.*.name'))->toBe(DRAWER_SECTIONS)
        ->and($busy->json('sections.*.name'))->toBe(DRAWER_SECTIONS);
    ApiContract::matches($empty, 'GET', '/companies/{company}/drawer');
    ApiContract::matches($busy, 'GET', '/companies/{company}/drawer');
});

it('ukáže nejvýš tři poslední dny, kdy něco bylo, od nejnovějšího; dnešek se jmenuje Dnes', function () {
    $company = Companies::find($this->company);
    $this->travelTo('2026-11-02 09:00:00');
    Conversations::assistantTexts($company, $this->userId, 4);
    $this->travelTo('2026-11-03 09:00:00');
    Conversations::assistantTexts($company, $this->userId, 2);
    $this->travelTo('2026-11-04 09:00:00');
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/conversation/messages/".Str::uuid7(), ['text' => 'Jen já.'])->assertOk();
    $this->travelTo('2026-11-05 09:00:00');
    Conversations::assistantTexts($company, $this->userId, 5);
    $this->travelTo('2026-11-06 09:00:00');
    Conversations::assistantTexts($company, $this->userId, 1);

    $entry = drawerEntry($this);

    expect($entry->json('today'))->toBe('2026-11-06')
        ->and($entry->json('recent_days'))->toBe([
            ['date' => '2026-11-06', 'things' => 1, 'line' => 'Dnes · 1 věc'],
            ['date' => '2026-11-05', 'things' => 5, 'line' => 'čtvrtek · 5 věcí'],
            ['date' => '2026-11-03', 'things' => 2, 'line' => 'úterý · 2 věci'],
        ]);
});

it('dokud se nic nestalo, dny jsou prázdné a přihrádky tu jsou', function () {
    $this->travelTo('2026-11-06 09:00:00');

    $entry = drawerEntry($this);

    expect($entry->json('today'))->toBe('2026-11-06')
        ->and($entry->json('recent_days'))->toBe([])
        ->and($entry->json('sections'))->toHaveCount(9);
});

it('firma A s ID firmy B dostane 404', function () {
    ['company' => $foreign, 'user' => $owner] = CompanyDetailsApi::owner($this);
    Conversations::assistantText(Companies::find($foreign), $owner->id);

    $this->withToken($this->token)->getJson("/api/companies/{$foreign}/drawer")->assertNotFound();
});

it('kolega ve stejné firmě moje dny nevidí', function () {
    $this->travelTo('2026-11-06 09:00:00');
    ['token' => $colleagueToken, 'user' => $colleague] = CompanyDetailsApi::owner($this);
    Companies::addMember(Companies::find($this->company), $colleague, 'member');
    Conversations::assistantTexts(Companies::find($this->company), $this->userId, 3);

    $mine = drawerEntry($this);
    $theirs = $this->withToken($colleagueToken)->getJson("/api/companies/{$this->company}/drawer")->assertOk();

    expect($mine->json('recent_days.0.things'))->toBe(3)
        ->and($theirs->json('recent_days'))->toBe([]);
});

it('každý zaregistrovaný druh záznamu patří do přihrádky, která existuje', function () {
    $kinds = app(RecordKinds::class)->all();
    $sections = app(Sections::class)->names();

    expect($kinds)->not->toBe([])->and($sections)->toBe(DRAWER_SECTIONS);
    foreach ($kinds as $kind) {
        expect($sections)->toContain($kind->section());
    }
});
