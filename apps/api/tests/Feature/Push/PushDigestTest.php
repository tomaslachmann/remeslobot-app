<?php

use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\People\Person;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Push\PushDigest;
use App\Domain\Push\PushMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/*
 * Složení oznámení (#1143) bez databáze: věci bez zákazníka se neslučují a obálka má vždy strop délky.
 */

function openProposal(string $text, ?Person $customer = null, ?string $room = null, string $type = 'notice'): OpenProposal
{
    $proposal = new Proposal(['type' => $type, 'subject_type' => 'room', 'subject_id' => $room ?? (string) Str::uuid7(), 'payload' => ['text' => $text], 'status' => 'pending']);
    $proposal->id = (string) Str::uuid7();
    $proposal->created_at = CarbonImmutable::now();

    return new OpenProposal($proposal, new AnswerOptions([]), [], null, $room, $customer);
}

function personNamed(string $name): Person
{
    $person = new Person(['display_name' => $name]);
    $person->id = (string) Str::uuid7();

    return $person;
}

/** Délka obálky, jak ji poskytovatelé počítají: celý JSON zprávy v bajtech. */
function envelopeBytes(PushMessage $message): int
{
    return strlen((string) json_encode(['title' => $message->title, 'body' => $message->body, 'actions' => $message->actions, 'data' => $message->data, 'key' => $message->collapseKey], JSON_UNESCAPED_UNICODE));
}

beforeEach(function () {
    $this->since = CarbonImmutable::now()->subMinute();
    // Parťák s jiným jménem než výchozím (#457); bez databáze, proto ne z firmy.
    app()->instance(AssistantPersonas::class, new class implements AssistantPersonas
    {
        public function of(string $companyId): AssistantPersona
        {
            return new AssistantPersona('Tomáš', AssistantGender::Male, TradesmanAddress::Informal);
        }
    });
});

it('věc bez zákazníka a bez místnosti má vlastní klíč a neslučuje se s jinou', function () {
    $digest = app(PushDigest::class);
    $one = openProposal('První věc.');
    $two = openProposal('Druhá věc.');

    $both = $digest->build([$one, $two], $this->since, 'firma');
    $single = $digest->build([$one], $this->since, 'firma');

    expect($both->collapseKey)->toBe('digest:firma')
        ->and($both->title)->toBe('Tomáš ti dává vědět')
        ->and($single->collapseKey)->toBe('proposal:'.$one->proposal->id)
        ->and($single->title)->toBe('Tomáš')
        ->and($digest->build([$two], $this->since, 'firma')->collapseKey)->not->toBe($single->collapseKey);
});

it('místnost bez člověka (skryté číslo) je neznámý zákazník', function () {
    $message = app(PushDigest::class)->build([openProposal('Ahoj.', room: (string) Str::uuid7())], $this->since, 'firma');

    expect($message->title)->toBe('Neznámý zákazník');
});

it('souhrn má kartu o čísle z kontaktů se zadrženou zprávou, i když je v rozhovoru: číslo ano, nic dalšího', function () {
    $card = openProposal('', type: 'question');
    $card->proposal->subject_type = 'conversation';
    $card->proposal->payload = ['kind' => 'phone_contact', 'phone' => '+420602111222'];
    $ordinary = openProposal('Kartu z rozhovoru vidí v aplikaci.', type: 'question');
    $ordinary->proposal->subject_type = 'conversation';
    $ordinary->proposal->payload = ['kind' => 'text', 'text' => 'Kartu z rozhovoru vidí v aplikaci.', 'options' => ['Jo', 'Ne']];

    $message = app(PushDigest::class)->build([$ordinary, $card], $this->since, 'firma');

    expect($message->data['proposal_id'])->toBe($card->proposal->id)
        ->and($message->body)->toBe('Z čísla +420 602 111 222 mi přišla zpráva. Máš ho v kontaktech, ale mezi zákazníky ho neznám. Je to zákazník?');
});

it('dlouhá věta a dlouhé jméno se vejdou do obálky', function () {
    $long = str_repeat('Příliš žluťoučký kůň úpěl ďábelské ódy. ', 400);
    $message = app(PushDigest::class)->build([openProposal($long, personNamed(str_repeat('Ž', 500)))], $this->since, 'firma');

    expect(mb_strlen($message->body))->toBeLessThanOrEqual(600)
        ->and(mb_strlen($message->title))->toBeLessThanOrEqual(80)
        ->and(envelopeBytes($message))->toBeLessThan(2500);
});

it('několik desítek zákazníků je oznámení se třemi jmény a počtem dalších', function () {
    $items = array_map(fn (int $i) => openProposal(str_repeat('x', 1000), personNamed("Zákazník číslo {$i}")), range(1, 40));

    $message = app(PushDigest::class)->build($items, $this->since, 'firma');

    // Oznámení nečekají na rozhodnutí (#1822): nepočítají se do „Čeká na tebe“.
    expect($message->title)->toBe('Tomáš ti dává vědět')
        ->and($message->body)->toBe('Zákazník číslo 1 (1), Zákazník číslo 2 (1), Zákazník číslo 3 (1) a další (37)')
        ->and(envelopeBytes($message))->toBeLessThan(1000);
});

it('víc věcí jednoho zákazníka s dlouhými větami se vejde do obálky', function () {
    $customer = personNamed('Jana Nováková');
    $items = array_map(fn (int $i) => openProposal(str_repeat('ž', 3000), $customer), range(1, 10));

    $message = app(PushDigest::class)->build($items, $this->since, 'firma');

    expect(envelopeBytes($message))->toBeLessThan(3000);
});
