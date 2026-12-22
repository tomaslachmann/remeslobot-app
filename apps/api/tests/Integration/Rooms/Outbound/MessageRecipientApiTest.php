<?php

use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\People\Actions\SetPreferredChannel;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\InitiatedBy;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Actions\RunStatement;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\FixedTurnOrigins;
use Tests\Support\Rules;

/*
 * Kudy a kam odejde zpráva, o které karta rozhoduje (#788): výpis návrhů to skládá při čtení (`recipient`: kanál, adresa,
 * případně jméno), stejnou cestou jako odeslání, takže ukáže dnešní stav, ne kopii z okamžiku vzniku karty. Čte to jen
 * přihlášený člen firmy.
 *
 * | Karta | Situace | `recipient` |
 * |---|---|---|
 * | strop zpráv | SMS / e-mail | kanál a adresa |
 * | strop zpráv | zpráva navazuje na vzkaz kontaktní osoby | její adresa a jméno |
 * | strop zpráv | výloha (kanál bez adresy), kanál nedoručuje | výloha jen s kanálem, nedoručuje: chybí |
 * | schválení zprávy | odpověď na vstup SMS / e-mailem; na starší vstup; kanál na přání | kanál vstupu (přání) a jeho adresa |
 * | schválení zprávy | zahajovaná zpráva bez vstupu, člověk si přeje kanál | kanál přání a jeho adresa |
 * | schválení zprávy | změna kontaktu před schválením | nová adresa |
 * | schválení zprávy | příjemce je kontaktní osoba | adresa i jméno kontaktní osoby |
 * | schválení zprávy | bez kontaktu, kanál nedoručuje, zákaz kontaktu, vstup zmizel | chybí |
 * | schválení zprávy | schválení by ji odmítlo: vlastní text Báry se zákazem / „mluvím jen já“ / „nikdy nezahajuj“, zahajovaná zpráva s dohodou | chybí a schválení ji odmítne |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    // Příkazy držené z dřívějška drží i skutečný e-mailový ovladač; po výměně za testovací je registr příkazů vzniká znovu.
    app()->forgetInstance(DeferredCommands::class);
    ['token' => $this->token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
});
afterEach(fn () => Outbound::resetClock());

/**
 * Zákazník v kanálu `$channel` s pěti zahajovanými zprávami: šestá stropem stáhne kartu; `$before` dostane zákazníka před
 * první zprávou a zprávy pak navazují na jeho vstup (zahajovaná zpráva kontaktní osobě nejde, #137). Vrací zákazníka.
 *
 * @return array{room: string, input: string, person: string}
 */
function customerOverLimit(mixed $test, string $channel, ?Closure $before = null): array
{
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($test->company, $channel);
    $before === null ? null : $before($customer);
    foreach (range(1, 5) as $ignored) {
        expect(Outbound::send($test->company, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant, $before === null ? null : $customer['input'])->ok())->toBeTrue();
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

    expect($list->json('proposals.0.recipient'))->toBe(['channel' => 'sms', 'address' => '+420731000111'])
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

    expect(listedLimitCards($this)->json('proposals.0.recipient'))->toBe(['channel' => 'email', 'address' => 'jan.novak@example.test']);
});

it('výloha adresu nemá, jen kanál', function () {
    customerOverLimit($this, 'storefront');

    expect(listedLimitCards($this)->json('proposals.0.recipient'))->toBe(['channel' => 'storefront']);
});

it('karta stropu u zprávy, která navazuje na vzkaz kontaktní osoby, ukáže její číslo a jméno', function () {
    customerOverLimit($this, 'sms', function (array $customer) {
        $contact = People::create($this->company, 'Eva Nováková', '+420731000333');
        CompanyActions::run($this->company, new RunStatement('update room_messages set author_person_id = ? where id = ?', [$contact, $customer['input']]));
    });

    expect(listedLimitCards($this)->json('proposals.0.recipient'))->toBe(['channel' => 'sms', 'address' => '+420731000333', 'name' => 'Eva Nováková']);
});

it('e-mail, který teď nedoručí, kanál ani adresu nemá', function () {
    TestTransport::$address = 'jan.novak@example.test';
    customerOverLimit($this, 'email');
    TestTransport::$reaches = false;

    expect(listedLimitCards($this)->json('proposals.0'))->not->toHaveKey('recipient');
});

/**
 * Karta schválení odpovědi zákazníkovi `$customer`: na vstup `$replyTo` (`null` = bez vstupu), případně kanálem na přání.
 *
 * @param  array{room: string, input: string, person: string}  $customer
 */
function replyCard(mixed $test, array $customer, ?string $replyTo, ?string $channel = null): string
{
    $call = CustomerReplyCommand::call(InitiatedBy::Assistant, ['text' => 'Dobrý den, přijedeme ve čtvrtek.'], $replyTo, channel: $channel);

    return Proposals::approval($test->company, $customer['room'], ['type' => $call->name, 'input' => $call->input], text: 'Poslat odpověď?');
}

/** @return array<string, mixed>|null */
function replyRecipient(mixed $test): ?array
{
    $list = $test->withToken($test->token)->getJson("/api/companies/{$test->company->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');

    return $list->json('proposals.0.recipient');
}

it('karta schválení odpovědi na SMS ukáže SMS a číslo, na které odpověď odejde', function () {
    $customer = Outbound::customer($this->company, 'sms');
    replyCard($this, $customer, $customer['input']);

    expect(replyRecipient($this))->toBe(['channel' => 'sms', 'address' => '+420731000111']);
});

it('karta schválení odpovědi na e-mail ukáže e-mail a adresu z odeslání kanálu', function () {
    TestTransport::$address = 'jan.novak@example.test';
    $customer = Outbound::customer($this->company, 'email');
    replyCard($this, $customer, $customer['input']);

    expect(replyRecipient($this))->toBe(['channel' => 'email', 'address' => 'jan.novak@example.test']);
});

it('odpověď na starší vstup jde kanálem toho vstupu, ne kanálem poslední zprávy', function () {
    TestTransport::$address = 'jan.novak@example.test';
    $customer = Outbound::customer($this->company, 'sms');
    Outbound::write($this->company, $customer, 'email');
    replyCard($this, $customer, $customer['input']);

    expect(replyRecipient($this)['channel'])->toBe('sms');
});

it('kanál na přání jde před kanálem vstupu, když jím jde psát', function () {
    TestTransport::$address = 'jan.novak@example.test';
    $customer = Outbound::customer($this->company, 'sms');
    replyCard($this, $customer, $customer['input'], 'email');

    expect(replyRecipient($this))->toBe(['channel' => 'email', 'address' => 'jan.novak@example.test']);
});

it('kanál na přání, kterým teď nejde psát, kartu nenechá nic ukázat, stejně jako ho odmítne odeslání', function () {
    $customer = Outbound::customer($this->company, 'sms');
    replyCard($this, $customer, $customer['input'], 'email');
    TestTransport::$reaches = false;

    expect(replyRecipient($this))->toBeNull();
});

it('zahajovaná zpráva bez vstupu jde kanálem, který si člověk přeje, stejně jako při odeslání (#1996)', function () {
    TestTransport::$address = 'jan.novak@example.test';
    $customer = Outbound::customer($this->company, 'sms');
    People::run($this->company, new SetPreferredChannel($customer['person'], 'email'));
    replyCard($this, $customer, null);

    expect(replyRecipient($this))->toBe(['channel' => 'email', 'address' => 'jan.novak@example.test']);
});

it('člověk bez kontaktu ani zákaz kontaktu: karta schválení kanál ani adresu nemá', function () {
    $customer = Outbound::customer($this->company, 'sms');
    replyCard($this, $customer, $customer['input']);
    expect(replyRecipient($this))->not->toBeNull();

    DB::connection(Connections::OWNER)->table('person_identifiers')->where('person_id', $customer['person'])->delete();
    expect(replyRecipient($this))->toBeNull();
});

it('zákaz kontaktu před schválením: karta kanál ani adresu nemá', function () {
    $customer = Outbound::customer($this->company, 'sms');
    replyCard($this, $customer, $customer['input']);
    CompanyActions::run($this->company, new SetContactRefusal($customer['person'], true));

    expect(replyRecipient($this))->toBeNull();
});

it('po změně kontaktu před schválením karta ukáže novou adresu', function () {
    $customer = Outbound::customer($this->company, 'sms');
    replyCard($this, $customer, $customer['input']);
    expect(replyRecipient($this)['address'])->toBe('+420731000111');

    DB::connection(Connections::OWNER)->table('person_identifiers')->where('person_id', $customer['person'])->update(['value_normalized' => '+420602222333']);

    expect(replyRecipient($this)['address'])->toBe('+420602222333');
});

it('odpověď kontaktní osobě ukáže její adresu a jméno, ne jméno zákazníka místnosti', function () {
    $customer = Outbound::customer($this->company, 'sms');
    $contact = People::create($this->company, 'Eva Nováková', '+420731000333');
    CompanyActions::run($this->company, new RunStatement('update room_messages set author_person_id = ? where id = ?', [$contact, $customer['input']]));
    replyCard($this, $customer, $customer['input']);

    expect(replyRecipient($this))->toBe(['channel' => 'sms', 'address' => '+420731000333', 'name' => 'Eva Nováková']);
});

it('kartu schválení nevidí nepřihlášený ani člen jiné firmy', function () {
    $customer = Outbound::customer($this->company, 'sms');
    replyCard($this, $customer, $customer['input']);

    $this->flushHeaders()->getJson("/api/companies/{$this->company->id}/proposals")->assertUnauthorized();
    ['token' => $other] = CompanyDetailsApi::owner($this);
    $foreign = $this->withToken($other)->getJson("/api/companies/{$this->company->id}/proposals");

    expect($foreign->status())->toBeGreaterThanOrEqual(400)->and($foreign->getContent())->not->toContain('731000111');
});

it('adresu nevidí nepřihlášený ani člen jiné firmy', function () {
    customerOverLimit($this, 'sms');
    $number = '420731000111';

    $this->flushHeaders()->getJson("/api/companies/{$this->company->id}/proposals")->assertUnauthorized();
    ['token' => $other] = CompanyDetailsApi::owner($this);
    $foreign = $this->withToken($other)->getJson("/api/companies/{$this->company->id}/proposals");

    expect($foreign->status())->toBeGreaterThanOrEqual(400)->and($foreign->getContent())->not->toContain($number);
});

/** Řemeslník kartu `$card` schválí a exekutor ji provede; vrátí výsledek karty. */
function approvedOutcome(mixed $test, string $card): ?SettlementOutcome
{
    Queue::fake();
    Proposals::answer($test->company, Proposals::tradesman($test->company), $card, ['decision' => 'approve']);
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);

    return Proposals::load($test->company, $card)->outcome;
}

it('vlastní text Báry na pokyn řemeslníka: zákaz, „mluvím jen já“ i „nikdy nezahajuj“ kartu nenechá nic ukázat a schválení ji odmítne', function (Closure $forbid) {
    FixedTurnOrigins::allow(InitiatedBy::Tradesman);
    $customer = Outbound::customer($this->company, 'sms');
    $call = CustomerReplyCommand::call(InitiatedBy::Tradesman, ['text' => 'Dobrý den, přijdu zítra v osm.', 'topic' => 'messages'], null, OwnTextReply::NAME);
    $card = Proposals::approval($this->company, $customer['room'], ['type' => $call->name, 'input' => $call->input], text: 'Poslat zprávu?');
    expect(replyRecipient($this))->toBe(['channel' => 'sms', 'address' => '+420731000111']);

    $forbid($this->company, $customer['person']);

    expect(replyRecipient($this))->toBeNull()
        ->and(approvedOutcome($this, $card))->toBe(SettlementOutcome::Failed);
})->with([
    'zákaz kontaktu' => [fn (Company $company, string $person) => CompanyActions::run($company, new SetContactRefusal($person, true))],
    '„mluvím jen já“' => [fn (Company $company, string $person) => Outbound::silent($company, $person)],
    '„nikdy nezahajuj“' => [fn (Company $company, string $person) => Rules::agree($company, 'never_initiate', 'person', $person, Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages'])],
]);

it('zahajovaná zpráva Hlídače s dohodou „nikdy nezahajuj“: karta nic neukáže, zařazení ji odmítne', function () {
    $customer = Outbound::customer($this->company, 'sms');
    $card = replyCard($this, $customer, null);
    expect(replyRecipient($this))->not->toBeNull();

    Rules::agree($this->company, 'never_initiate', 'person', $customer['person'], Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']);

    expect(replyRecipient($this))->toBeNull()
        ->and(approvedOutcome($this, $card))->toBe(SettlementOutcome::Failed);
});

it('odpověď zákazníkovi z jeho tahu s dohodou „nikdy nezahajuj“: není to zahajovaná zpráva, karta adresu ukáže dál', function () {
    FixedTurnOrigins::allow(InitiatedBy::Reply, customer: true);
    $customer = Outbound::customer($this->company, 'sms');
    $call = CustomerReplyCommand::call(InitiatedBy::Reply, ['text' => 'Dobrý den, přijedeme ve čtvrtek.'], $customer['input']);
    Proposals::approval($this->company, $customer['room'], ['type' => $call->name, 'input' => $call->input], text: 'Poslat odpověď?');

    Rules::agree($this->company, 'never_initiate', 'person', $customer['person'], Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']);

    expect(replyRecipient($this))->toBe(['channel' => 'sms', 'address' => '+420731000111']);
});
