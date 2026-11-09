<?php

use App\Domain\Assistant\Subjects\Conversation\EntryDigest;
use App\Domain\Company\Company;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Rooms\Outbound\ApprovedMessages;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversation\CustomerReplyCards;
use Tests\Support\Outbound;
use Tests\Support\Proposals;

/*
 * Výtah historie zná výsledek karty (#805, rozbor v #802): co Bára s řemeslníkem vyřídila, co a komu
 * odešlo. Slova zákazníka a odeslaný text jsou jen data. Konzumenti vidí jen commitnuté události,
 * proto čistá databáze.
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    TradesmanTurns::install();
    Outbound::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake();
    $this->scene = Appointments::scene();
    CustomerReplyCards::drain();
});

const DIGEST_ASKED = 'Dobrý den, kolik by stála podlaha v obýváku?';
const DIGEST_REPLY = 'Podlaha vyjde zhruba na 30 tisíc, přesně to řekne řemeslník po zaměření.';

/** @return list<array<string, mixed>> výtah celé historie rozhovoru řemeslníka scény */
function digestHistory(Appointments $scene): array
{
    return UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, fn () => app(EntryDigest::class)->briefs(
        array_values(ConversationEntry::query()->orderBy('seq')->get()->all()),
        'Europe/Prague',
    )));
}

/** Odchozí zpráva, kterou karta schválila. */
function digestSent(Company $company, string $room, string $card): RoomMessage
{
    return collect(Outbound::outgoing($company, $room))->sole(fn (RoomMessage $message) => $message->proposal_id === $card);
}

it('schválená karta: výtah nese výsledek, zákazníka, místnost, kanál, odeslaný text a slova zákazníka jako data', function () {
    $reply = CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, DIGEST_ASKED, DIGEST_REPLY);
    $sent = digestSent($this->scene->company, $reply['room'], $reply['card']);

    [$entry] = digestHistory($this->scene);

    expect($entry)->toMatchArray(['author' => 'assistant', 'proposal_id' => $reply['card']])
        ->and($entry['outcome'])->toBe([
            'result' => 'approved',
            'customer' => 'Jan Novák',
            'room_id' => $reply['room'],
            'channel' => 'storefront',
            'sent' => ['text' => $sent->body, 'status' => $sent->status?->value],
            'customer_message' => ['source' => 'storefront', 'customer' => 'Jan Novák', 'text' => DIGEST_ASKED],
        ])
        ->and($sent->body)->toContain(DIGEST_REPLY);
});

it('dlouhá odpověď: výtah nese jen prvních 300 znaků a že je zkrácená', function () {
    $long = str_repeat('Podlahu položíme ve středu, přijedeme v osm ráno. ', 10);
    $reply = CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, DIGEST_ASKED, $long);

    $sent = digestHistory($this->scene)[0]['outcome']['sent'];

    expect(grapheme_strlen($sent['text']))->toBe(ApprovedMessages::MAX_LENGTH)
        ->and($sent['truncated'])->toBeTrue()
        ->and(digestSent($this->scene->company, $reply['room'], $reply['card'])->body)->toStartWith($sent['text']);
});

it('zamítnutá karta: výtah nese výsledek, zákazníka a místnost, nic neodešlo', function () {
    $reply = CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, DIGEST_ASKED, DIGEST_REPLY, 'decline');

    expect(digestHistory($this->scene)[0]['outcome'])->toBe(['result' => 'declined', 'customer' => 'Jan Novák', 'room_id' => $reply['room']])
        ->and(Outbound::outgoing($this->scene->company, $reply['room']))->toBe([]);
});

it('karta, která čeká, výsledek ve výtahu nemá', function () {
    $company = $this->scene->company;
    $card = Proposals::id(Proposals::raise($company, 'question', ['kind' => 'text', 'text' => 'Kdy můžeš k Novákům?', 'options' => ['zítra']], $this->scene->workerId, subjectType: 'conversation'));
    CustomerReplyCards::drain();

    expect(digestHistory($this->scene))->toHaveCount(1)
        ->and(digestHistory($this->scene)[0])->toHaveKey('proposal_id', $card)->not->toHaveKey('outcome');
});

it('izolace firem: výtah ani čtení odeslaných zpráv nevidí kartu, místnost ani zákazníka jiné firmy', function () {
    $other = Appointments::scene(Companies::create('Novák instalace'), '602111222');
    $theirs = CustomerReplyCards::decided($other->company, $other->workerId, 'Tajná zpráva firmy B.', 'Odpověď firmy B.', phone: '+420731000222');
    CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, DIGEST_ASKED, DIGEST_REPLY);

    $history = json_encode(digestHistory($this->scene), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    expect($history)->not->toContain('firmy B')->not->toContain($theirs['room'])->not->toContain($theirs['card'])
        ->and(CompanyContext::run($this->scene->company->id, fn () => app(ApprovedMessages::class)->ofProposals([$theirs['card']])))->toBe([])
        ->and(CompanyContext::run($other->company->id, fn () => array_keys(app(ApprovedMessages::class)->ofProposals([$theirs['card']]))))->toBe([$theirs['card']]);
});
