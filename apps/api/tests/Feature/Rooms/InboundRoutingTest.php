<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Replies\HandoffTemplate;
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
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageRejected;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\Initiated\InitiatedChannel;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\Support\Sms\VonageWebhooks;

/*
 * Směrování zprávy kontaktní osoby (#137) přes příjem zpráv (šev 1).
 *
 * | Situace | Místnost |
 * |---|---|
 * | kontaktní osoba jediné zakázky, i dokončené, a víc zakázek téhož zákazníka | zákazníka, autorem je ona, roli zákazník nedostane |
 * | kontaktní osoba zakázek dvou zákazníků (i když je jedna právě dokončená nebo jich má jeden víc) | vlastní, Bára se zeptá (`ContactJobsAtHandTest`, `ContactJobQuestionTest`) |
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

/** Modul směrování jen pro test: zprávu každého odesílatele pošle do místnosti `$personId`, nebo se zeptá na `$jobs`. */
function routingModule(string $name, ?string $personId, array $jobs = []): InboundRoute
{
    return new class($name, $personId, $jobs) implements InboundRoute
    {
        public function __construct(private string $routeName, private ?string $personId, private array $jobs) {}

        public function name(): string
        {
            return $this->routeName;
        }

        public function roomPersonId(string $authorPersonId): ?string
        {
            return $this->personId;
        }

        public function jobsToAsk(string $authorPersonId): array
        {
            return $this->jobs;
        }

        public function customersOf(string $personId): array
        {
            return [];
        }
    };
}

function routingRegister(InboundRoute $route): void
{
    app()->instance("test.route.{$route->name()}", $route);
    app()->tag(["test.route.{$route->name()}"], RoomsServiceProvider::INBOUND_ROUTES);
}

it('SMS od kontaktní osoby zakázek jediného zákazníka je v jeho místnosti, autorem je ona a zákazníkem se nestane', function (bool $completed, int $moreJobs) {
    [$a] = Companies::two();
    $contact = routingContact($a);
    [$customer, $job] = routingJob($a, $contact);
    if ($completed) {
        routingComplete($a, $job);
    }
    for ($i = 0; $i < $moreJobs; $i++) {
        expect(Jobs::run($a, new AddJobContact(Jobs::create($a, $customer, "Podlaha {$i}"), $contact))->ok())->toBeTrue();
    }

    $received = Rooms::sms($a, ROUTING_CONTACT, 'Klíče jsou u sousedky.');
    $message = Rooms::message($a, (string) $received->messageId);

    expect($received->senderPersonId)->toBe($contact)
        ->and(Rooms::owners($a))->toBe([$customer])
        ->and($message->author_person_id)->toBe($contact)
        ->and($message->sender_identifier_id)->not->toBeNull()
        ->and(People::load($a, $contact)['roles'])->toBe([])
        ->and(Rooms::sms($a, '+420777123456')->roomId)->toBe($received->roomId);
})->with([
    'otevřená zakázka' => [false, 0],
    'dokončená zakázka' => [true, 0],
    'dvě zakázky téhož zákazníka' => [false, 1],
    'tři zakázky téhož zákazníka, jedna dokončená' => [true, 2],
]);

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
    'zakázky dvou zákazníků, jedna právě dokončená' => [function (Company $a, string $contact, string $customer, string $job) {
        routingComplete($a, $job);
        routingJob($a, $contact, '+420777999888');
    }],
    'dvě zakázky téhož zákazníka a jedna jiného' => [function (Company $a, string $contact, string $customer) {
        Jobs::run($a, new AddJobContact(Jobs::create($a, $customer, 'Podlaha'), $contact));
        routingJob($a, $contact, '+420777999888');
    }],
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

    // Otázka na zakázky třetího modulu by jejich spor nerozhodla.
    routingRegister(routingModule('test_asking', null, [(string) Str::uuid7()]));

    $received = Rooms::sms($a, '+420731000111');

    expect(Rooms::owners($a))->toBe([$received->senderPersonId])
        ->and(Rooms::message($a, (string) $received->messageId)->awaits_job_choice)->toBeFalse();
});

it('registr směrování odmítne modul nesprávného typu i dva moduly se stejným jménem', function () {
    expect(fn () => new InboundRoutes([new stdClass]))->toThrow(LogicException::class, 'neimplementuje')
        ->and(fn () => new InboundRoutes([routingModule('job_contact', null), routingModule('job_contact', null)]))
        ->toThrow(LogicException::class, 'Směrování příchozí zprávy job_contact je registrovaný dvakrát');
});

/*
 * Odpověď kontaktní osobě, jejíž zprávu směrování (#137) uložilo do místnosti zákazníka, přes skutečného dispečera.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník už oznámení AI dostal, píše kontaktní osoba | první odpověď jí ho nese, druhá ne, další zákazníkovi taky ne |
 * | zpráva zákazníkovi se právě odesílá | odpověď kontaktní osobě na ni nečeká |
 * | odpověď kontaktní osobě | na její číslo, ne na číslo zákazníka |
 * | kontaktní osoba v režimu „mluvím jen já“ | jiná šablona než předání jí neodejde |
 * | zahajovaná zpráva Báry, naposledy psala kontaktní osoba | zákazníkovi jeho kanálem; „Píšu sám“ jí |
 * | dotaz kontaktní osoby z portálu, dřív psala e-mailem | odpověď jde e-mailem, i když je v jiné místnosti |
 */

const ROUTED_CUSTOMER = '+420731000111';

const ROUTED_CONTACT = '+420602111222';

const ROUTED_DISCLOSURE = 'Dobrý den, jsem Bára, AI asistentka řemeslníka. ';

/** Kontaktní osoba zakázky zákazníka `$customer` s jedním kontaktem; vrátí její ID. */
function routedContact(Company $company, string $customer, string $type, string $value): string
{
    $created = People::run($company, new CreatePerson('Jana Nováková', identifiers: [['type' => $type, 'value' => $value]]));
    $contact = (string) $created->data['person_id'];
    expect(Jobs::run($company, new AddJobContact(Jobs::create($company, $customer), $contact))->ok())->toBeTrue();

    return $contact;
}

function routedHandoff(Company $company, string $room, string $input): RoomMessage
{
    return Outbound::queued($company, Outbound::send($company, $room, new HandoffTemplate, InitiatedBy::Reply, $input));
}

describe('odpověď kontaktní osobě', function () {
    beforeEach(function () {
        Outbound::registerTestModules();
        Outbound::at('2026-11-03 10:00');
        $this->company = Companies::create('Hájek podlahy');
        $this->customer = Outbound::customer($this->company, 'sms', ROUTED_CUSTOMER);
    });

    afterEach(fn () => Outbound::resetClock());

    it('kontaktní osoba dostane oznámení AI sama za sebe, i když ho zákazník v téže místnosti už má', function () {
        ['room' => $room, 'input' => $input, 'person' => $person] = $this->customer;
        routedContact($this->company, $person, 'phone', ROUTED_CONTACT);
        $disclosed = fn (string $answered): bool => CompanyContext::run($this->company->id, fn () => app(CustomerOutbox::class)->openingDisclosure($room, $answered)) !== null;
        $exchange = function (string $answered, string $at) use ($room, $disclosed): array {
            $told = $disclosed($answered);
            $message = routedHandoff($this->company, $room, $answered);
            Outbound::dispatch($at);

            return [$told, Outbound::message($this->company, $message->id)->ai_disclosure];
        };

        $toCustomer = $exchange($input, '2026-11-03 10:02');
        $first = $exchange((string) Rooms::sms($this->company, ROUTED_CONTACT, 'Kdy přijedete?')->messageId, '2026-11-03 10:04');
        $second = $exchange((string) Rooms::sms($this->company, ROUTED_CONTACT, 'A kolik vás bude?')->messageId, '2026-11-03 10:06');
        $again = $exchange((string) Rooms::sms($this->company, ROUTED_CUSTOMER, 'Děkuji.')->messageId, '2026-11-03 10:08');

        expect([$toCustomer, $first, $second, $again])->toBe([[true, true], [true, true], [false, false], [false, false]])
            ->and(array_column(Outbound::sms(), 'phone'))->toBe([ROUTED_CUSTOMER, ROUTED_CONTACT, ROUTED_CONTACT, ROUTED_CUSTOMER])
            ->and(Outbound::sms()[1]['text'])->toStartWith(ROUTED_DISCLOSURE)
            ->and(Outbound::sms()[2]['text'])->not->toStartWith(ROUTED_DISCLOSURE);
    });

    it('odpověď kontaktní osobě s oznámením na odesílanou zprávu zákazníkovi nečeká: oznámení dluží každému zvlášť', function () {
        $room = $this->customer['room'];
        routedContact($this->company, $this->customer['person'], 'email', 'jana@novakova.cz');
        $toCustomer = Outbound::write($this->company, $this->customer, 'email');
        $fromContact = Rooms::receive($this->company, new IncomingMessage('email', 'postmark', (string) Str::uuid7(), 'Píšu za manžela.', senderAddress: 'jana@novakova.cz'));
        routedHandoff($this->company, $room, $toCustomer);
        Outbound::at('2026-11-03 10:00:10');
        $reply = routedHandoff($this->company, $room, (string) $fromContact->messageId);
        $whileSending = null;
        TestTransport::$sending = function () use ($reply, &$whileSending): string {
            TestTransport::$sending = null;
            app(Dispatcher::class)->dispatchQueued($this->company->id, $reply->id);
            $whileSending = Outbound::message($this->company, $reply->id);

            return 'sent';
        };

        Outbound::dispatch('2026-11-03 10:02');

        expect($whileSending)->status->toBe(OutboundStatus::Sent)->ai_disclosure->toBeTrue();
    });

    it('kontaktní osobě v režimu „mluvím jen já“ odejde jen šablona předání, i když zákazník v režimu není', function () {
        $contact = routedContact($this->company, $this->customer['person'], 'phone', ROUTED_CONTACT);
        Outbound::silent($this->company, $contact);
        $received = Rooms::sms($this->company, ROUTED_CONTACT, 'Kdy přijedete?');

        $result = Outbound::send($this->company, (string) $received->roomId, new ReminderTemplate, InitiatedBy::Reply, (string) $received->messageId);

        expect($result->data['code'] ?? null)->toBe('silent_mode')
            ->and(Outbound::roomPerson($this->company, (string) $received->roomId))->toBe($contact);
    });

    it('na dotaz z portálu dostane kontaktní osoba odpověď kanálem své zprávy z místnosti zákazníka', function () {
        $contact = routedContact($this->company, $this->customer['person'], 'email', 'jana@novakova.cz');
        $email = Rooms::receive($this->company, new IncomingMessage('email', 'postmark', (string) Str::uuid7(), 'Píšu za manžela.', senderAddress: 'jana@novakova.cz'));
        $question = Rooms::receive($this->company, new IncomingMessage('portal', 'portal', (string) Str::uuid7(), 'Mám dotaz.', senderPersonId: $contact));

        $message = routedHandoff($this->company, (string) $question->roomId, (string) $question->messageId);

        expect($email->roomId)->toBe($this->customer['room'])
            ->and($question->roomId)->not->toBe($email->roomId)
            ->and(Outbound::message($this->company, $message->id)->channel)->toBe('email');
    });

    it('po zprávě kontaktní osoby jde zahajovaná zpráva Báry zákazníkovi, „Píšu sám“ dál jí', function () {
        $room = $this->customer['room'];
        routedContact($this->company, $this->customer['person'], 'email', 'jana@novakova.cz');
        Rooms::receive($this->company, new IncomingMessage('email', 'postmark', (string) Str::uuid7(), 'Píšu za manžela.', senderAddress: 'jana@novakova.cz'));
        [$initiated, $own, $toCustomer] = CompanyContext::run($this->company->id, fn () => [
            app(InitiatedChannel::class)->of($room), app(PersonContact::class)->ofLastWriter($room)->replyChannel, app(PersonContact::class)->offer($this->customer['person'])->replyChannel,
        ]);

        $fromAssistant = Outbound::queued($this->company, Outbound::send($this->company, $room, new ReminderTemplate, InitiatedBy::Assistant));
        $fromTradesman = Outbound::queued($this->company, CompanyContext::run($this->company->id, fn () => app(TradesmanMessages::class)->write(Outbound::tradesman($this->company), $room, 'Díky, vím o tom.', null, 'pisu-sam')));

        expect([$initiated, $own, $toCustomer])->toBe(['sms', 'email', 'sms'])
            ->and([$fromAssistant->channel, $fromAssistant->reply_to_id])->toBe(['sms', $this->customer['input']])
            ->and($fromTradesman->channel)->toBe('email')
            ->and($fromTradesman->reply_to_id)->not->toBe($this->customer['input']);
    });

    it('aplikace nabídne u „Píšu sám“ kanál kontaktní osoby, která psala naposledy', function () {
        ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
        $company = Companies::find($companyId);
        $customer = Outbound::customer($company, 'sms', ROUTED_CUSTOMER);
        routedContact($company, $customer['person'], 'email', 'jana@novakova.cz');
        Rooms::receive($company, new IncomingMessage('email', 'postmark', (string) Str::uuid7(), 'Píšu za manžela.', senderAddress: 'jana@novakova.cz'));

        $this->withToken($token)->getJson("/api/companies/{$companyId}/rooms/{$customer['room']}")->assertOk()
            ->assertJsonPath('reply_channel', 'email');
    });

    it('zpráva ze skrytého čísla v místnosti zákazníka se počítá za jeho: zahajovaná zpráva na ni naváže', function () {
        $hidden = Rooms::sms($this->company, null, 'To jsem já, z jiného telefonu.', roomPersonId: $this->customer['person']);

        $message = Outbound::queued($this->company, Outbound::send($this->company, $this->customer['room'], new ReminderTemplate, InitiatedBy::Assistant));

        expect($message->reply_to_id)->toBe($hidden->messageId);
    });
});
