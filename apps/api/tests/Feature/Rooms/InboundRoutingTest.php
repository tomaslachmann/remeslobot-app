<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\Actions\RemoveJobContact;
use App\Domain\Jobs\JobStatus;
use App\Domain\People\Actions\AddPersonRole;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Rooms\Actions\ReceiveMessage;
use App\Domain\Rooms\InboundRouting\InboundRoute;
use App\Domain\Rooms\InboundRouting\InboundRoutes;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\MessageRejected;
use App\Domain\Rooms\RoomsServiceProvider;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\Support\Sms\VonageWebhooks;

/*
 * Směrování zprávy kontaktní osoby (#137) přes příjem zpráv (šev 1).
 *
 * | Situace | Místnost |
 * |---|---|
 * | kontaktní osoba jediné zakázky, i dokončené | zákazníka, autorem je ona, roli zákazník nedostane |
 * | kontaktní osoba zakázek dvou zákazníků (i když je jedna dokončená), dvou zakázek téhož zákazníka | vlastní |
 * | kontaktní osoba, která je sama zákazník (jiné zakázky, i bez zakázky) | vlastní |
 * | kontaktní osoba v režimu „mluvím jen já“ | vlastní: režim platí pro člověka místnosti |
 * | odebraná kontaktní osoba, zákazník s vymazanými údaji | vlastní |
 * | opakované doručení po přidání nebo odebrání kontaktní osoby | uložená zpráva, nic nového |
 * | odesílatel určený adaptérem (portál, výloha) | vlastní |
 * | místnost určená volajícím | ta, směrování ji nepřebije |
 * | skryté číslo, totéž ID zprávy v jiném hovoru | kolize ID, jako bez směrování |
 * | táž osoba u zakázky jiné firmy | vlastní |
 * | dva moduly směrování ukážou na různé lidi | vlastní |
 */

const ROUTING_CONTACT = '+420602111222';

/** Zakázka nového zákazníka s kontaktní osobou `$contact`; vrátí [zákazník, zakázka]. */
function routingJob(Company $company, string $contact, string $phone = '+420777123456'): array
{
    $customer = People::create($company, 'Jan Novák', $phone);
    $job = Jobs::create($company, $customer);
    expect(Jobs::run($company, new AddJobContact($job, $contact))->ok())->toBeTrue();

    return [$customer, $job];
}

function routingContact(Company $company): string
{
    return People::create($company, 'Jana Nováková', ROUTING_CONTACT, roles: []);
}

function routingComplete(Company $company, string $job): void
{
    $result = Jobs::asTradesman($company, new OverrideJobStatus($job, JobStatus::Completed, Jobs::load($company, $job)->version));
    expect($result->ok())->toBeTrue((string) $result->reason);
}

/** Modul směrování jen pro test: zprávu každého odesílatele pošle do místnosti `$personId`. */
function routingModule(string $name, ?string $personId): InboundRoute
{
    return new class($name, $personId) implements InboundRoute
    {
        public function __construct(private string $routeName, private ?string $personId) {}

        public function name(): string
        {
            return $this->routeName;
        }

        public function roomPersonId(string $authorPersonId): ?string
        {
            return $this->personId;
        }
    };
}

function routingRegister(InboundRoute $route): void
{
    app()->instance("test.route.{$route->name()}", $route);
    app()->tag(["test.route.{$route->name()}"], RoomsServiceProvider::INBOUND_ROUTES);
}

it('SMS od kontaktní osoby jediné zakázky je v místnosti zákazníka, autorem je ona a zákazníkem se nestane', function (bool $completed) {
    [$a] = Companies::two();
    $contact = routingContact($a);
    [$customer, $job] = routingJob($a, $contact);
    if ($completed) {
        routingComplete($a, $job);
    }

    $received = Rooms::sms($a, ROUTING_CONTACT, 'Klíče jsou u sousedky.');
    $message = Rooms::message($a, (string) $received->messageId);

    expect($received->senderPersonId)->toBe($contact)
        ->and(Rooms::owners($a))->toBe([$customer])
        ->and($message->author_person_id)->toBe($contact)
        ->and($message->sender_identifier_id)->not->toBeNull()
        ->and(People::load($a, $contact)['roles'])->toBe([])
        ->and(Rooms::sms($a, '+420777123456')->roomId)->toBe($received->roomId);
})->with(['otevřená zakázka' => [false], 'dokončená zakázka' => [true]]);

it('SMS z webhooku Vonage od kontaktní osoby skončí v místnosti zákazníka', function () {
    [$a] = Companies::two();
    $secret = VonageWebhooks::configureSecret();
    config(['vonage.assistant_number' => ['number' => '+420228880000', 'company_id' => $a->id]]);
    [$customer] = routingJob($a, routingContact($a));

    VonageWebhooks::post($this, VonageWebhooks::inboundSms('420602111222', '420228880000', 'Přijeďte až po obědě.', (string) Str::uuid()), $secret)->assertNoContent();

    expect(Rooms::owners($a))->toBe([$customer]);
});

it('e-mail kontaktní osoby se směruje stejně: rozhoduje odesílatel, ne kanál', function () {
    [$a] = Companies::two();
    $created = People::run($a, new CreatePerson('Jana Nováková', identifiers: [['type' => 'email', 'value' => 'jana@novakova.cz']]));
    [$customer] = routingJob($a, (string) $created->data['person_id']);

    $received = Rooms::receive($a, new IncomingMessage('email', 'postmark', '<1@mail>', 'Píšu za manžela.', senderAddress: 'jana@novakova.cz'));

    expect(Rooms::owners($a))->toBe([$customer])
        ->and($received->senderPersonId)->toBe($created->data['person_id']);
});

it('když není jasné, za koho kontaktní osoba píše, zpráva jde do její vlastní místnosti', function (Closure $arrange) {
    [$a] = Companies::two();
    $contact = routingContact($a);
    [$customer, $job] = routingJob($a, $contact);
    $arrange($a, $contact, $customer, $job);

    $received = Rooms::sms($a, ROUTING_CONTACT, 'Kdy přijedete?');

    expect($received->senderPersonId)->toBe($contact)
        ->and(Rooms::owners($a))->toBe([$contact]);
})->with([
    'zakázky dvou zákazníků' => [fn (Company $a, string $contact) => routingJob($a, $contact, '+420777999888')],
    'zakázky dvou zákazníků, jedna dokončená' => [function (Company $a, string $contact, string $customer, string $job) {
        routingComplete($a, $job);
        routingJob($a, $contact, '+420777999888');
    }],
    'dvě zakázky téhož zákazníka' => [fn (Company $a, string $contact, string $customer) => Jobs::run($a, new AddJobContact(Jobs::create($a, $customer, 'Podlaha'), $contact))],
    'sama je zákazníkem jiné zakázky' => [fn (Company $a, string $contact) => Jobs::create($a, $contact, 'Její kuchyň')],
    'sama je zákazník bez zakázky' => [fn (Company $a, string $contact) => People::run($a, new AddPersonRole($contact, PersonRole::Customer))],
    'je v režimu „mluvím jen já“' => [fn (Company $a, string $contact) => Outbound::silent($a, $contact)],
    'už kontaktní osobou není' => [fn (Company $a, string $contact, string $customer, string $job) => Jobs::run($a, new RemoveJobContact($job, $contact))],
    'zákazník má vymazané údaje' => [function (Company $a, string $contact, string $customer) {
        $result = CompanyActions::run($a, new ErasePerson($customer), actor: Actor::tradesman($a->id, (string) Str::uuid7()));
        expect($result->ok())->toBeTrue((string) $result->reason);
    }],
]);

it('opakované doručení po změně kontaktní osoby je táž zpráva, ne kolize ani druhá zpráva', function (bool $contactFirst) {
    [$a] = Companies::two();
    $contact = routingContact($a);
    [, $job] = routingJob($a, $contact);
    $change = fn (bool $isContact) => Jobs::run($a, $isContact ? new AddJobContact($job, $contact) : new RemoveJobContact($job, $contact));
    $change($contactFirst);

    $first = Rooms::sms($a, ROUTING_CONTACT, id: 'msg-1');
    $change(! $contactFirst);
    $again = Rooms::sms($a, ROUTING_CONTACT, id: 'msg-1');

    expect($again->rejected)->toBeNull()
        ->and($again->duplicate)->toBeTrue()
        ->and($again->messageId)->toBe($first->messageId)
        ->and($again->roomId)->toBe($first->roomId)
        ->and(People::count($a, 'room_messages'))->toBe(1);
})->with(['mezitím odebraná' => [true], 'mezitím přidaná' => [false]]);

it('opakované doručení po změně kontaktní osoby pozná i samotná akce příjmu', function () {
    [$a] = Companies::two();
    $contact = routingContact($a);
    [, $job] = routingJob($a, $contact);
    $receive = fn () => People::run($a, new ReceiveMessage('sms', 'telnyx', 'msg-1', 'text', authorPersonId: $contact, routed: true));
    $first = $receive();
    Jobs::run($a, new RemoveJobContact($job, $contact));

    $again = $receive();

    expect($again->data)->toBe([...$first->data, 'duplicate' => true]);
});

it('odesílatele, kterého určil adaptér, nesměruje: portál a výloha píšou do vlastní místnosti', function (string $channel) {
    [$a] = Companies::two();
    $contact = routingContact($a);
    routingJob($a, $contact);

    Rooms::receive($a, new IncomingMessage($channel, $channel, 'msg-1', 'Mám dotaz.', senderPersonId: $contact));

    expect(Rooms::owners($a))->toBe([$contact]);
})->with(['portal', 'storefront']);

it('místnost, kterou určil volající, směrování nepřebije', function () {
    [$a] = Companies::two();
    $contact = routingContact($a);
    routingJob($a, $contact);
    $other = People::create($a, 'SVJ Lipová 12', '+420777999888');

    $result = People::run($a, new ReceiveMessage('sms', 'telnyx', 'msg-1', 'text', authorPersonId: $contact, roomPersonId: $other, routed: true));

    expect($result->ok())->toBeTrue()
        ->and(Rooms::owners($a))->toBe([$other]);
});

it('skryté číslo: totéž ID zprávy z jiného hovoru je kolize, ne opakované doručení', function () {
    [$a] = Companies::two();
    $call = fn (string $id) => Rooms::receive($a, new IncomingMessage('phone', 'telnyx', 'msg-1', 'Ozvěte se.', conversationKey: $id));

    expect($call('call-1')->rejected)->toBeNull()
        ->and($call('call-1')->duplicate)->toBeTrue()
        ->and($call('call-2')->rejected)->toBe(MessageRejected::PROVIDER_MESSAGE_CONFLICT);
});

it('kontaktní osoba sloučená do jiného člověka píše za zákazníka dál', function () {
    [$a] = Companies::two();
    $contact = routingContact($a);
    [$customer] = routingJob($a, $contact);
    $into = People::create($a, 'Jana N.', '+420602333444', roles: []);
    People::merge($a, $contact, $into);

    $result = People::run($a, new ReceiveMessage('sms', 'telnyx', 'msg-1', 'text', authorPersonId: $contact, routed: true));

    expect($result->data['author_person_id'])->toBe($into)
        ->and(Rooms::room($a, $result->data['room_id'])->person_id)->toBe($customer);
});

it('zakázka jiné firmy zprávu nesměruje', function () {
    [$a, $b] = Companies::two();
    routingJob($b, routingContact($b));
    $contact = routingContact($a);

    Rooms::sms($a, ROUTING_CONTACT);

    expect(Rooms::owners($a))->toBe([$contact])
        ->and(Rooms::owners($b))->toBe([]);
});

it('modul směrování registrovaný jen v testu určí místnost beze změny příjmu', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'SVJ Lipová 12', '+420777123456');
    routingRegister(routingModule('test_route', $customer));

    $received = Rooms::sms($a, '+420731000111');

    expect(Rooms::owners($a))->toBe([$customer])
        ->and($received->senderPersonId)->not->toBe($customer);
});

it('když moduly ukážou na různé lidi, zpráva jde do vlastní místnosti odesílatele', function () {
    [$a] = Companies::two();
    foreach (['test_first' => '+420777123456', 'test_second' => '+420777999888'] as $name => $phone) {
        routingRegister(routingModule($name, People::create($a, 'Zákazník', $phone)));
    }

    $received = Rooms::sms($a, '+420731000111');

    expect(Rooms::owners($a))->toBe([$received->senderPersonId]);
});

it('registr směrování odmítne modul nesprávného typu i dva moduly se stejným jménem', function () {
    expect(fn () => new InboundRoutes([new stdClass]))->toThrow(LogicException::class, 'neimplementuje')
        ->and(fn () => new InboundRoutes([routingModule('job_contact', null), routingModule('job_contact', null)]))
        ->toThrow(LogicException::class, 'Směrování příchozí zprávy job_contact je registrovaný dvakrát');
});
