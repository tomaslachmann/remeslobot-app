<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Odpověď kontaktní osobě, jejíž zprávu směrování (#137) uložilo do místnosti zákazníka, přes skutečného dispečera.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník už oznámení AI dostal, píše kontaktní osoba | první odpověď jí ho nese, druhá ne, další zákazníkovi taky ne |
 * | zpráva zákazníkovi se právě odesílá | odpověď kontaktní osobě na ni nečeká |
 * | odpověď kontaktní osobě | na její číslo, ne na číslo zákazníka |
 * | kontaktní osoba v režimu „mluvím jen já“ | jiná šablona než předání jí neodejde |
 * | dotaz kontaktní osoby z portálu, dřív psala e-mailem | odpověď jde e-mailem, i když je v jiné místnosti |
 */

const ROUTED_CUSTOMER = '+420731000111';

const ROUTED_CONTACT = '+420602111222';

const ROUTED_DISCLOSURE = 'Dobrý den, jsem Bára, AI asistentka řemeslníka. ';

beforeEach(function () {
    Outbound::registerTestModules();
    Outbound::at('2026-11-03 10:00');
    $this->company = Companies::create('Hájek podlahy');
    $this->customer = Outbound::customer($this->company, 'sms', ROUTED_CUSTOMER);
});

afterEach(fn () => Outbound::resetClock());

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
