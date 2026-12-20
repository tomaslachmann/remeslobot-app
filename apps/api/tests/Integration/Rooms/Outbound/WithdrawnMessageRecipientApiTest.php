<?php

use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\InitiatedBy;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;

/*
 * Adresa na kartě stropu zpráv (#788): výpis návrhů ji skládá při čtení (`recipient`), stejnou cestou jako odeslání
 * (`Transport::address()`), takže ukáže dnešní kontakt člověka, ne kopii z okamžiku vzniku karty. Čte ji jen
 * přihlášený člen firmy.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    ['token' => $this->token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
});
afterEach(fn () => Outbound::resetClock());

/**
 * Zákazník v kanálu `$channel` s pěti zahajovanými zprávami: šestá stropem stáhne kartu. Vrací zákazníka.
 *
 * @return array{room: string, input: string, person: string}
 */
function customerOverLimit(mixed $test, string $channel): array
{
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($test->company, $channel);
    foreach (range(1, 5) as $ignored) {
        expect(Outbound::send($test->company, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant)->ok())->toBeTrue();
    }
    Outbound::dispatch('2026-11-03 10:01');
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    return $customer;
}

/** @return TestResponse<Response> */
function listedLimitCards(mixed $test): TestResponse
{
    $list = $test->withToken($test->token)->getJson("/api/companies/{$test->company->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');

    return $list;
}

it('karta stropu u SMS nese číslo, na které zpráva půjde, a nic ukládat do obsahu karty nemusí', function () {
    customerOverLimit($this, 'sms');
    $list = listedLimitCards($this);

    expect($list->json('proposals.0.recipient'))->toBe(['address' => '+420731000111'])
        ->and($list->json('proposals.0.payload.withdrawal'))->not->toHaveKey('address');
});

it('po změně kontaktu před rozhodnutím karta ukáže novou adresu, ne tu z okamžiku vzniku', function () {
    $customer = customerOverLimit($this, 'sms');
    expect(listedLimitCards($this)->json('proposals.0.recipient.address'))->toBe('+420731000111');

    DB::connection(Connections::OWNER)->table('person_identifiers')->where('person_id', $customer['person'])->update(['value_normalized' => '+420602222333']);

    expect(listedLimitCards($this)->json('proposals.0.recipient.address'))->toBe('+420602222333');
});

it('karta stropu u e-mailu nese adresu z odeslání kanálu', function () {
    TestTransport::$address = 'jan.novak@example.test';
    customerOverLimit($this, 'email');

    expect(listedLimitCards($this)->json('proposals.0.recipient'))->toBe(['address' => 'jan.novak@example.test']);
});

it('adresa chybí tam, kam zpráva nepůjde: kanál bez adresy a kanál, který teď nedoručí', function () {
    customerOverLimit($this, 'storefront');
    expect(listedLimitCards($this)->json('proposals.0'))->not->toHaveKey('recipient');
});

it('e-mail, který teď nedoručí, adresu nemá', function () {
    TestTransport::$address = 'jan.novak@example.test';
    customerOverLimit($this, 'email');
    TestTransport::$reaches = false;

    expect(listedLimitCards($this)->json('proposals.0'))->not->toHaveKey('recipient');
});

it('adresu nevidí nepřihlášený ani člen jiné firmy', function () {
    customerOverLimit($this, 'sms');
    $number = '420731000111';

    $this->flushHeaders()->getJson("/api/companies/{$this->company->id}/proposals")->assertUnauthorized();
    ['token' => $other] = CompanyDetailsApi::owner($this);
    $foreign = $this->withToken($other)->getJson("/api/companies/{$this->company->id}/proposals");

    expect($foreign->status())->toBeGreaterThanOrEqual(400)->and($foreign->getContent())->not->toContain($number);
});
