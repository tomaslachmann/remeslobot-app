<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Subjects\Conversation\EntryDigest;
use App\Domain\Company\Company;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Outbound\ApprovedMessages;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversation\CustomerReplyCards;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Výtah historie zná výsledek karty (#805, rozbor v #802): co Bára s řemeslníkem vyřídila, komu
 * a jakou zprávu karta dala do místnosti a jestli odešla. Slova zákazníka a text zprávy jsou jen
 * data. Konzumenti vidí jen commitnuté události, proto čistá databáze.
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    Proposals::registerTestModules();
    // Testovací moduly návrhů nahradí odchozí zprávy záznamníkem; výtah čte skutečnou zprávu v místnosti.
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    TradesmanTurns::install();
    Outbound::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake();
    $this->scene = Appointments::scene();
    CustomerReplyCards::drain();
});

const DIGEST_ASKED = 'Dobrý den, kolik by stála podlaha v obýváku?';
const DIGEST_REPLY = 'Podlaha vyjde zhruba na 30 tisíc, přesně to řekne řemeslník po zaměření.';
const DIGEST_ASKED_DATA = ['source' => 'storefront', 'customer' => 'Jan Novák', 'text' => DIGEST_ASKED];

/** @return list<array<string, mixed>> výtah celé historie rozhovoru řemeslníka scény */
function digestHistory(Appointments $scene): array
{
    return UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, fn () => app(EntryDigest::class)->briefs(
        array_values(ConversationEntry::query()->orderBy('seq')->get()->all()),
        'Europe/Prague',
    )));
}

/** @return array<string, mixed> výsledek karty `$card` ve výtahu (odkaz na kartu s výsledkem), jinak prázdné */
function digestOutcome(Appointments $scene, string $card): array
{
    return collect(digestHistory($scene))->first(fn (array $said) => ($said['proposal_id'] ?? null) === $card && isset($said['outcome']))['outcome'] ?? [];
}

/** Zpráva, kterou karta dala do místnosti. */
function digestMessage(Company $company, string $room, string $card): RoomMessage
{
    return collect(Outbound::outgoing($company, $room))->sole(fn (RoomMessage $message) => $message->proposal_id === $card);
}

/** Karta testovacího příkazu z tahu pro zákazníka nad místností z SMS bez jména. */
function digestCommandCard(Appointments $scene, string $phone, array $input = []): array
{
    $received = Rooms::sms($scene->company, $phone);
    $room = (string) $received->roomId;
    $card = Proposals::id(Proposals::send($scene->company, Proposals::make('approval', ['text' => 'Poslat?', 'command' => ['type' => 'test_command', 'input' => $input]], $room, turnId: Turns::finished($scene->company, AssistantMode::Customer, $room))));
    CustomerReplyCards::drain();

    return ['card' => $card, 'room' => $room, 'person' => (string) $received->senderPersonId];
}

it('schválená karta: výtah nese výsledek, zákazníka, místnost, kanál, zprávu se stavem a slova zákazníka jako data', function () {
    $reply = CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, DIGEST_ASKED, DIGEST_REPLY);
    $sent = digestMessage($this->scene->company, $reply['room'], $reply['card']);

    expect(digestOutcome($this->scene, $reply['card']))->toBe([
        'result' => 'approved',
        'customer' => 'Jan Novák',
        'room_id' => $reply['room'],
        'channel' => 'storefront',
        'message' => ['text' => $sent->body, 'status' => 'queued'],
        'customer_message' => DIGEST_ASKED_DATA,
    ])->and($sent->body)->toContain(DIGEST_REPLY);
});

it('dlouhá odpověď: výtah nese jen prvních 300 znaků a že je zkrácená', function () {
    $long = str_repeat('Podlahu položíme ve středu, přijedeme v osm ráno. ', 10);
    $reply = CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, DIGEST_ASKED, $long);

    $message = digestOutcome($this->scene, $reply['card'])['message'];

    expect(grapheme_strlen($message['text']))->toBe(ApprovedMessages::MAX_LENGTH)
        ->and($message['truncated'])->toBeTrue()
        ->and(digestMessage($this->scene->company, $reply['room'], $reply['card'])->body)->toStartWith($message['text']);
});

it('vrácená zpráva: výtah nese stav undone, ne že odešla', function () {
    $reply = CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, DIGEST_ASKED, DIGEST_REPLY);
    $message = digestMessage($this->scene->company, $reply['room'], $reply['card']);

    expect(Outbound::undo($this->scene->company, $message->id, Actor::tradesman($this->scene->company->id, $this->scene->workerId))->ok())->toBeTrue()
        ->and(digestOutcome($this->scene, $reply['card'])['message']['status'])->toBe('undone');
});

it('zamítnutá karta: výtah nese výsledek, zákazníka, místnost a slova zákazníka, zpráva není', function () {
    $reply = CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, DIGEST_ASKED, DIGEST_REPLY, 'decline');

    expect(digestOutcome($this->scene, $reply['card']))->toBe(['result' => 'declined', 'customer' => 'Jan Novák', 'room_id' => $reply['room'], 'customer_message' => DIGEST_ASKED_DATA])
        ->and(Outbound::outgoing($this->scene->company, $reply['room']))->toBe([]);
});

it('stažená karta (řemeslník potvrdil zrušení): výtah nese withdrawn, zpráva není', function () {
    $reply = CustomerReplyCards::raised($this->scene->company, DIGEST_ASKED, DIGEST_REPLY);
    $this->travel(25)->hours();
    Proposals::followUp();
    expect(app(DomainProposals::class)->confirmCancel(Actor::tradesman($this->scene->company->id, $this->scene->workerId), $reply['card'], (string) Str::uuid7())->ok())->toBeTrue();
    CustomerReplyCards::drain();

    expect(digestOutcome($this->scene, $reply['card']))->toBe(['result' => 'withdrawn', 'customer' => 'Jan Novák', 'room_id' => $reply['room'], 'customer_message' => DIGEST_ASKED_DATA]);
});

it('neprovedená karta u zákazníka bez jména: výsledek failed a zákazník podle identifikátoru', function () {
    $card = digestCommandCard($this->scene, '+420602333444', ['fail' => true]);
    Proposals::answer($this->scene->company, $this->scene->workerId, $card['card'], ['decision' => 'approve']);
    CustomerReplyCards::drain();
    $shown = CompanyContext::run($this->scene->company->id, fn () => Person::query()->with('identifiers')->findOrFail($card['person'])->shownIdentifier());

    expect($shown)->not->toBeNull()
        ->and(digestOutcome($this->scene, $card['card']))->toBe(['result' => 'failed', 'customer' => $shown, 'room_id' => $card['room']]);
});

it('nadiktovaná zpráva: výtah nese zprávu, ale ne poslední zprávu zákazníka z místnosti', function () {
    $reply = CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, 'Kape mi baterie.', 'Řemeslník přijede zítra v deset.', dictatedBy: $this->scene->workerId);

    $outcome = digestOutcome($this->scene, $reply['card']);

    expect($outcome)->toMatchArray(['result' => 'approved', 'customer' => 'Jan Novák', 'room_id' => $reply['room'], 'channel' => 'storefront'])
        ->and($outcome)->not->toHaveKey('customer_message')
        ->and(json_encode($outcome, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))->not->toContain('baterie');
});

it('karta, která čeká, výsledek ve výtahu nemá', function () {
    $reply = CustomerReplyCards::raised($this->scene->company, DIGEST_ASKED, DIGEST_REPLY, dictatedBy: $this->scene->workerId);

    expect(collect(digestHistory($this->scene))->where('proposal_id', $reply['card'])->all())->not->toBeEmpty()
        ->and(digestOutcome($this->scene, $reply['card']))->toBe([]);
});

it('vyřízená karta bez místnosti nese jen výsledek; starou kartu s obsahem, který registr nezná, výtah přežije', function () {
    $company = $this->scene->company;
    $card = Proposals::id(Proposals::raise($company, 'question', ['kind' => 'text', 'text' => 'Kdy můžeš k Novákům?', 'options' => ['zítra']], $this->scene->workerId, subjectType: 'conversation'));
    CustomerReplyCards::drain();
    Proposals::answer($company, $this->scene->workerId, $card, ['text' => 'Zítra po obědě.']);
    CustomerReplyCards::drain();

    expect(digestOutcome($this->scene, $card))->toBe(['result' => 'answered']);

    DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['payload' => json_encode(['kind' => 'retired_kind', 'text' => 'Kdy?'], JSON_THROW_ON_ERROR)]);

    expect(digestOutcome($this->scene, $card))->toBe(['result' => 'answered']);

    // Zrušený celý druh karty: odpověď řemeslníka na ni ve výtahu zůstane, jen bez znění otázky.
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['type' => 'retired_type']);

    expect(digestOutcome($this->scene, $card))->toBe(['result' => 'answered'])
        ->and(collect(digestHistory($this->scene))->firstWhere('text', 'Zítra po obědě.'))->not->toHaveKey('in_reply_to');
});

it('fakta neprovedené odpovědi: zkrácený schválený text nese, že je zkrácený', function () {
    $reply = CustomerReplyCards::raised($this->scene->company, DIGEST_ASKED, DIGEST_REPLY);
    $long = str_repeat('Podlahu položíme ve středu, přijedeme v osm ráno. ', 10);
    $facts = fn (string $text) => CompanyContext::run($this->scene->company->id, fn () => app(CustomerReplyCommand::class)->failureFacts([
        $reply['card'] => ['subject' => new SubjectRef('room', $reply['room']), 'input' => ['reply' => ['text' => $text]]],
    ])[$reply['card']]);

    expect($facts(DIGEST_REPLY))->toBe(['customer' => 'Jan Novák', 'approved_message' => DIGEST_REPLY])
        ->and($facts($long))->toBe(['customer' => 'Jan Novák', 'approved_message' => grapheme_substr($long, 0, ApprovedMessages::MAX_LENGTH), 'approved_message_truncated' => true]);
});

it('izolace firem: výtah ani čtení zpráv karet nevidí kartu, místnost ani zákazníka jiné firmy', function () {
    $other = Appointments::scene(Companies::create('Novák instalace'), '602111222');
    $theirs = CustomerReplyCards::decided($other->company, $other->workerId, 'Tajná zpráva firmy B.', 'Odpověď firmy B.', phone: '+420731000222');
    CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, DIGEST_ASKED, DIGEST_REPLY);

    $history = json_encode(digestHistory($this->scene), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    expect($history)->not->toContain('firmy B')->not->toContain($theirs['room'])->not->toContain($theirs['card'])
        ->and(CompanyContext::run($this->scene->company->id, fn () => app(ApprovedMessages::class)->ofProposals([$theirs['card']])))->toBe([])
        ->and(CompanyContext::run($other->company->id, fn () => array_keys(app(ApprovedMessages::class)->ofProposals([$theirs['card']]))))->toBe([$theirs['card']]);
});
