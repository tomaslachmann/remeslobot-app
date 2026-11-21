<?php

use App\Domain\Company\Company;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Outbound;
use Tests\Support\Proposals;

/*
 * Zákaz kontaktu v API (#1038 část 3; zakladatel 12. 11. 2026: „Jen pro Báru, řemeslník s varováním“): člověk místnosti
 * nese `contact_refused`, v hlavičce místnosti i na kartě návrhu, aby aplikace řemeslníka před odesláním upozornila
 * („Píšu sám“, „napiš mu…“). Bez zákazu klíč v odpovědi není. Řemeslníkovi zákaz odeslání neblokuje.
 */

afterEach(fn () => Outbound::resetClock());

beforeEach(function () {
    Outbound::at('2026-11-03 10:00');
    ['token' => $this->token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
    $this->customer = Outbound::customer($this->company, 'sms');
    $this->roomUrl = "/api/companies/{$this->company->id}/rooms/{$this->customer['room']}";
});

function refusalApiRefuse(Company $company, string $person, bool $refused = true): void
{
    expect(CompanyActions::run($company, new SetContactRefusal($person, $refused))->ok())->toBeTrue();
}

it('hlavička místnosti řekne, že zákazník nechce zprávy od Báry', function () {
    refusalApiRefuse($this->company, $this->customer['person']);

    $room = $this->withToken($this->token)->getJson($this->roomUrl)->assertOk();
    ApiContract::matches($room, 'GET', '/companies/{company}/rooms/{room}');

    expect($room->json('person.contact_refused'))->toBeTrue();
});

it('bez zákazu, i po „zase pište“, klíč v hlavičce místnosti není', function () {
    $before = $this->withToken($this->token)->getJson($this->roomUrl)->assertOk()->json('person');
    refusalApiRefuse($this->company, $this->customer['person']);
    refusalApiRefuse($this->company, $this->customer['person'], false);

    $after = $this->withToken($this->token)->getJson($this->roomUrl)->assertOk()->json('person');

    expect($before)->not->toHaveKey('contact_refused')
        ->and($after)->not->toHaveKey('contact_refused');
});

it('karta návrhu v místnosti nese tentýž zákaz u zákazníka', function () {
    refusalApiRefuse($this->company, $this->customer['person']);
    Proposals::raise($this->company, 'notice', ['text' => 'Hotovo.'], $this->customer['room'], subjectType: 'room');

    $list = $this->withToken($this->token)->getJson("/api/companies/{$this->company->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');

    expect($list->json('proposals.0.customer.contact_refused'))->toBeTrue();
});

it('„Píšu sám“ zákazníkovi se zákazem: zpráva se zařadí a odejde, zákaz ji neblokuje', function () {
    refusalApiRefuse($this->company, $this->customer['person']);

    $response = $this->withToken($this->token)->postJson("{$this->roomUrl}/messages", ['text' => 'V sobotu jsem tam v 8.'], IdempotencyKey::header())->assertCreated();
    ApiContract::matches($response, 'POST', '/companies/{company}/rooms/{room}/messages');
    Outbound::dispatch('2026-11-03 10:02');

    $sent = Outbound::message($this->company, $response->json('id'));
    expect([$sent->initiated_by, $sent->status])->toBe([InitiatedBy::Tradesman, OutboundStatus::Sent]);
});
