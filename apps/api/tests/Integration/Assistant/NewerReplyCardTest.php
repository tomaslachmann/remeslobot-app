<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Gate\SilentCustomer\SilentModeQuestion;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Novější karta odpovědi nahradí starou (#1990 bod 3, zakladatel 13. 12. 2026: „Novější nahradí starou (Doporučeno)“ –
 * starší karta odpovědi témuž zákazníkovi se stáhne, zůstane jen aktuální; Bára o tom nemluví). Šev 3: tahy s fake
 * modelem nad skutečným režimem zákazník. Nahrazení je tentýž krok jako u otázek (`SupersedeProposal`): nová karta
 * je nástupce staré, takže slib zákazníkovi neodejde podruhé.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    PriceList::acceptSignatures();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    GrantedAreas::install(false);
    app(EventConsumers::class)->run();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

const NEWER_CARD_PHONE = '+420777123456';

/** @return list<array{id: string, status: string, supersedes_id: string|null, body: string|null}> karty odpovědi od nejstarší */
function newerCards(Company $company): array
{
    return array_map(fn (object $card): array => [
        'id' => $card->id,
        'status' => $card->status,
        'supersedes_id' => $card->supersedes_id,
        'body' => json_decode($card->payload, true)['command']['input']['reply']['text'] ?? null,
    ], CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')
        ->orderBy('created_at')->orderByRaw('supersedes_id is not null')->orderBy('id')->get()->all()));
}

/** @return list<string|null> šablony odchozích zpráv místnosti */
function newerTemplates(Company $company, string $room): array
{
    return CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $room)->where('direction', 'outbound')
        ->orderBy('created_at')->orderBy('id')->pluck('template')->all());
}

/** Místnost v režimu „mluvím jen já“ (každá odpověď jde na kartu) s první kartou odpovědi; vrátí místnost a model prvního tahu. */
function newerSilentRoom(Company $company): array
{
    $room = ReplyTurns::room($company);
    Outbound::silent($company, (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room)));
    $model = FakeModel::swap([ReplyTurns::call('Pošlete mi prosím fotku baterie.'), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);
    Rooms::sms($company, NEWER_CARD_PHONE, 'A kdy byste mohli přijet?');

    return [$room, $model];
}

it('zákazník napíše znovu a nová odpověď jde na kartu: starší karta se stáhne, čeká jen novější jako její nástupce', function () {
    $company = Companies::create('Hájek instalatérství');
    [$room] = newerSilentRoom($company);
    FakeModel::swap([ReplyTurns::call('Fotku baterie a kdy se vám hodí přijet?', [], 'call_second'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    $cards = newerCards($company);
    expect(array_column($cards, 'status'))->toBe(['withdrawn', 'pending'])
        ->and($cards[1]['supersedes_id'])->toBe($cards[0]['id'])
        ->and($cards[1]['body'])->toBe('Fotku baterie a kdy se vám hodí přijet?')
        ->and(newerTemplates($company, $room))->toBe([HandoffTemplate::NAME])
        ->and(Turns::handoffs($company))->toBe([])
        ->and(array_column(Turns::all($company), 'state'))->toBe(['done', 'done']);
});

it('Bára o nahrazení nic neví: výsledek nástroje je stejný jako u první karty', function () {
    $company = Companies::create('Hájek instalatérství');
    [$room, $first] = newerSilentRoom($company);
    $second = FakeModel::swap([ReplyTurns::call('Kde přesně baterie kape?', [], 'call_second'), ReplyTurns::checkPasses(), Reply::withText('Hotovo.')]);

    Turns::run($company, $room);

    expect(ReplyTurns::results($second))->toBe(ReplyTurns::results($first))
        ->and(array_column(newerCards($company), 'status'))->toBe(['withdrawn', 'pending']);
});

it('bez povolení cen: druhá cena na kartě nahradí první, čeká jediná', function () {
    $company = Companies::create('Hájek podlahy');
    $item = PriceList::confirmedItem($company);
    $room = (string) Rooms::sms($company, NEWER_CARD_PHONE, 'Kolik stojí vinyl na 12 m²?')->roomId;
    FakeModel::swap([ReplyTurns::call('Pokládka vinylu na 12 m² vyjde {claim:1}.', [['kind' => 'price', 'price_item_id' => $item, 'quantity' => 12]], 'call_first'), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);
    Rooms::sms($company, NEWER_CARD_PHONE, 'A kolik by to bylo na 20 m²?');
    FakeModel::swap([ReplyTurns::call('Pokládka vinylu na 20 m² vyjde {claim:1}.', [['kind' => 'price', 'price_item_id' => $item, 'quantity' => 20]], 'call_second'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    $cards = newerCards($company);
    expect(array_column($cards, 'status'))->toBe(['withdrawn', 'pending'])
        ->and($cards[1]['supersedes_id'])->toBe($cards[0]['id']);
});

it('schválená karta se nenahrazuje: nová karta vznikne vedle bez předchůdce', function () {
    $company = Companies::create('Hájek instalatérství');
    [$room] = newerSilentRoom($company);
    Proposals::answer($company, Proposals::tradesman($company), newerCards($company)[0]['id'], ['decision' => 'approve']);
    Turns::drainEvents();
    FakeModel::swap([ReplyTurns::call('Přijet můžeme ve čtvrtek.', [], 'call_second'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    $cards = newerCards($company);
    expect(array_column($cards, 'status'))->toBe(['answered', 'pending'])
        ->and($cards[1]['supersedes_id'])->toBeNull();
});

it('karta jiného zákazníka ani zpráva, kterou Bára nebo řemeslník zahajuje, se nenahrazuje', function (string $other) {
    $company = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($company);
    $target = $other === 'reply' ? Proposals::room($company, '+420777999888') : $room;
    $input = $other === 'reply' ? CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $target)->where('direction', 'inbound')->value('id')) : null;
    $call = CustomerReplyCommand::call(InitiatedBy::from($other), ['text' => 'Dobrý den, ozývám se.'], is_string($input) ? $input : null);
    $foreign = Proposals::approval($company, $target, ['type' => $call->name, 'input' => $call->input]);
    Outbound::silent($company, (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room)));
    FakeModel::swap([ReplyTurns::call('Pošlete mi prosím fotku baterie.'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    $cards = newerCards($company);
    expect(array_column($cards, 'status'))->toBe(['pending', 'pending'])
        ->and($cards[0]['id'])->toBe($foreign)
        ->and($cards[1]['supersedes_id'])->toBeNull();
})->with(['odpověď jinému zákazníkovi' => 'reply', 'zahajuje Bára' => 'assistant', 'píše řemeslník' => 'tradesman']);

it('obnovený tah po nahrazení: třetí karta nevznikne a řetěz zůstane', function () {
    $company = Companies::create('Hájek instalatérství');
    [$room] = newerSilentRoom($company);
    FakeModel::swap([ReplyTurns::call('Kde přesně baterie kape?', [], 'call_second'), ReplyTurns::checkPasses()]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');
    expect(fn () => Turns::run($company, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    FakeModel::swap([ReplyTurns::call('Kde přesně baterie kape?', [], 'call_second'), ReplyTurns::checkPasses(), Reply::withText('Hotovo.')]);

    Turns::run($company, $room);

    $cards = newerCards($company);
    expect(array_column($cards, 'status'))->toBe(['withdrawn', 'pending'])
        ->and($cards[1]['supersedes_id'])->toBe($cards[0]['id'])
        ->and(newerTemplates($company, $room))->toBe([HandoffTemplate::NAME]);
});

it('„mluvím jen já“ zastaví odpověď ve frontě: karta z ní nahradí starší čekající kartu odpovědi, opakované zpracování nic nezdvojí', function () {
    Outbound::at('2026-11-03 10:00');
    $company = Companies::create('Hájek podlahy');
    $item = PriceList::confirmedItem($company);
    $room = (string) Rooms::sms($company, NEWER_CARD_PHONE, 'Kolik stojí vinyl na 12 m²?')->roomId;
    FakeModel::swap([ReplyTurns::call('Pokládka vinylu na 12 m² vyjde {claim:1}.', [['kind' => 'price', 'price_item_id' => $item, 'quantity' => 12]], 'call_first'), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);
    Rooms::sms($company, NEWER_CARD_PHONE, 'A kdy byste mohli přijet?');
    FakeModel::swap([ReplyTurns::call('Pošlete mi prosím fotku podlahy.', [], 'call_second'), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);

    Outbound::silent($company, (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room)));
    Outbound::dispatch('2026-11-03 10:02');
    Turns::drainEvents();

    $stopped = CompanyContext::run($company->id, fn () => RoomMessage::query()->where('room_id', $room)->where('status', 'withdrawn')->firstOrFail());
    $again = CompanyContext::run($company->id, fn () => app(SilentModeQuestion::class)->ask($stopped, 1, null, null));

    $cards = newerCards($company);
    expect(array_column($cards, 'status'))->toBe(['withdrawn', 'pending'])
        ->and($cards[1]['supersedes_id'])->toBe($cards[0]['id'])
        ->and($cards[1]['body'])->toBe('Pošlete mi prosím fotku podlahy.')
        ->and($again?->ok())->toBeTrue();
});
