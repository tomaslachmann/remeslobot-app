<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\SupersedingApproval;
use App\Domain\Assistant\FollowUp\LeftWaiting\PrincipalWillReplyTemplate;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Replies\ReplyPendingTemplate;
use App\Domain\Assistant\Tools\ReplyCustomer\WaitingReply\WaitingReplyStands;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Actions\SupersedeProposal;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Informing\About;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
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

/** @return array<string, mixed> místnost, jak ji model dostal v prvním volání tahu */
function newerRoomContext(FakeModel $model): array
{
    $system = $model->prompts()[0]->system;
    $json = explode("\n", substr($system, (int) strpos($system, 'Místnost, ve které')), 2)[1];

    return json_decode(substr($json, 0, (int) strpos($json, "\n}") + 2), true, flags: JSON_THROW_ON_ERROR)['room'];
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
    FakeModel::swap([ReplyTurns::call('Fotku baterie a kdy se vám hodí přijet?', [], 'call_second', stands: false), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    $cards = newerCards($company);
    expect(array_column($cards, 'status'))->toBe(['withdrawn', 'pending'])
        ->and($cards[1]['supersedes_id'])->toBe($cards[0]['id'])
        ->and($cards[1]['body'])->toBe('Fotku baterie a kdy se vám hodí přijet?')
        ->and(newerTemplates($company, $room))->toBe([HandoffTemplate::NAME])
        ->and(Turns::handoffs($company))->toBe([])
        ->and(array_column(Turns::all($company), 'state'))->toBe(['done', 'done']);
});

it('dvě zprávy zákazníka po sobě: model před psaním vidí čekající odpověď celou, čeká jedna karta, nová ji nahradila', function () {
    $company = Companies::create('Hájek instalatérství');
    [$room, $first] = newerSilentRoom($company);
    $second = FakeModel::swap([ReplyTurns::call('Pošlete mi fotku baterie a napište, kdy se vám hodí přijet.', [], 'call_second', stands: false), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    $cards = newerCards($company);
    expect(array_column($cards, 'status'))->toBe(['withdrawn', 'pending'])
        ->and(newerRoomContext($first))->not->toHaveKey('waiting_reply')
        ->and(newerRoomContext($second)['waiting_reply'])->toBe(['id' => $cards[0]['id'], 'message_if_approved' => 'Pošlete mi prosím fotku baterie.'])
        ->and($cards[1]['supersedes_id'])->toBe($cards[0]['id']);
});

it('bez povolení cen: druhá cena na kartě nahradí první, čeká jediná', function () {
    $company = Companies::create('Hájek podlahy');
    [$room, $item] = newerPriceRoom($company, 'A kolik by to bylo na 20 m²?');
    FakeModel::swap([ReplyTurns::call('Pokládka vinylu na 20 m² vyjde {claim:1}.', [['kind' => 'price', 'price_item_id' => $item, 'quantity' => 20]], 'call_second', stands: false), ReplyTurns::checkPasses()]);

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

    $cards = collect(newerCards($company))->keyBy('id');
    $own = $cards->except($foreign)->sole();
    expect($cards)->toHaveCount(2)
        ->and($cards[$foreign]['status'])->toBe('pending')
        ->and($own['status'])->toBe('pending')
        ->and($own['supersedes_id'])->toBeNull();
})->with(['odpověď jinému zákazníkovi' => 'reply', 'zahajuje Bára' => 'assistant', 'píše řemeslník' => 'tradesman']);

it('obnovený tah po nahrazení: třetí karta nevznikne a řetěz zůstane', function () {
    $company = Companies::create('Hájek instalatérství');
    [$room] = newerSilentRoom($company);
    FakeModel::swap([ReplyTurns::call('Kde přesně baterie kape?', [], 'call_second', stands: false), ReplyTurns::checkPasses()]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');
    expect(fn () => Turns::run($company, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    FakeModel::swap([ReplyTurns::call('Kde přesně baterie kape?', [], 'call_second', stands: false), ReplyTurns::checkPasses(), Reply::withText('Hotovo.')]);

    Turns::run($company, $room);

    $cards = newerCards($company);
    expect(array_column($cards, 'status'))->toBe(['withdrawn', 'pending'])
        ->and($cards[1]['supersedes_id'])->toBe($cards[0]['id'])
        ->and(newerTemplates($company, $room))->toBe([HandoffTemplate::NAME]);
});

/**
 * Bez povolení cen: první zpráva dá kartu s cenou (a „ověřím a ozvu se“), druhá zpráva čeká na tah.
 *
 * @return array{string, string} místnost a položka ceníku
 */
function newerPriceRoom(Company $company, string $second = 'A kdy byste mohli přijet?'): array
{
    $item = PriceList::confirmedItem($company);
    $room = (string) Rooms::sms($company, NEWER_CARD_PHONE, 'Kolik stojí vinyl na 12 m²?')->roomId;
    FakeModel::swap([ReplyTurns::call('Pokládka vinylu na 12 m² vyjde {claim:1}.', [['kind' => 'price', 'price_item_id' => $item, 'quantity' => 12]], 'call_first'), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);
    Rooms::sms($company, NEWER_CARD_PHONE, $second);

    return [$room, $item];
}

it('odpověď rovnou, kterou model řekne, že čekající odpověď ruší: Bára ji stáhne a nic z ní neodejde', function () {
    $company = Companies::create('Hájek podlahy');
    [$room] = newerPriceRoom($company);
    FakeModel::swap([ReplyTurns::call('Pošlete mi prosím fotku podlahy.', [], 'call_second', stands: false), ReplyTurns::checkPasses(), Reply::withText('Hotovo.')]);

    Turns::run($company, $room);
    Turns::drainEvents();

    $bodies = implode("\n", array_column(Turns::outbound($company, $room), 'body'));
    expect(array_column(newerCards($company), 'status'))->toBe(['withdrawn'])
        ->and($bodies)->toContain('Pošlete mi prosím fotku podlahy.')
        ->and($bodies)->not->toContain('Pokládka vinylu')
        ->and(newerTemplates($company, $room))->not->toContain(PrincipalWillReplyTemplate::NAME)
        ->and(array_column(Turns::all($company), 'state'))->toBe(['done', 'done']);
});

it('odpověď rovnou, při které čekající odpověď platí: karta čeká dál a po schválení odejde (živá zkouška #2041 N2)', function () {
    $company = Companies::create('Hájek podlahy');
    [$room] = newerPriceRoom($company, 'Dobře, děkuji, tak zatím nashledanou.');
    FakeModel::swap([ReplyTurns::call('Děkuji, na shledanou.', [], 'call_second', stands: true), ReplyTurns::checkPasses(), Reply::withText('Hotovo.')]);
    Turns::run($company, $room);
    Turns::drainEvents();
    expect(array_column(newerCards($company), 'status'))->toBe(['pending']);

    Proposals::answer($company, Proposals::tradesman($company), newerCards($company)[0]['id'], ['decision' => 'approve']);
    Turns::drainEvents();

    $bodies = array_column(Turns::outbound($company, $room), 'body');
    expect(array_column(newerCards($company), 'status'))->toBe(['answered'])
        ->and(implode("\n", $bodies))->toContain('Děkuji, na shledanou.')
        ->and(end($bodies))->toContain('Pokládka vinylu na 12 m² vyjde');
});

it('odpověď rovnou bez rozhodnutí o čekající odpovědi: chyba nástroje, nic neodejde a karta čeká', function () {
    $company = Companies::create('Hájek podlahy');
    [$room] = newerPriceRoom($company);
    $model = FakeModel::swap([ReplyTurns::call('Pošlete mi prosím fotku podlahy.', [], 'call_second'), Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);

    Turns::run($company, $room);

    expect(ReplyTurns::results($model)[0][0])->toBe(WaitingReplyStands::MISSING)
        ->and(implode("\n", array_column(Turns::outbound($company, $room), 'body')))->not->toContain('Pošlete mi prosím fotku podlahy.')
        ->and(array_column(newerCards($company), 'status'))->toBe(['pending']);
});

it('bez čekající odpovědi pole nic neznamená: odpověď bez něj odejde rovnou', function () {
    $company = Companies::create('Hájek podlahy');
    $room = (string) Rooms::sms($company, NEWER_CARD_PHONE, 'A kdy byste mohli přijet?')->roomId;
    FakeModel::swap([ReplyTurns::call('Pošlete mi prosím fotku podlahy.', [], 'call_first'), ReplyTurns::checkPasses(), Reply::withText('Hotovo.')]);

    Turns::run($company, $room);

    expect(implode("\n", array_column(Turns::outbound($company, $room), 'body')))->toContain('Pošlete mi prosím fotku podlahy.')
        ->and(newerCards($company))->toBe([]);
});

it('celý řetěz z živé zkoušky: nástupce „ověřím a ozvu se“ znovu nepošle, po zamítnutí jedno „ozve se vám sám“ (#2041 N1, N3)', function () {
    $company = Companies::create('Hájek podlahy');
    [$room, $item] = newerPriceRoom($company, 'Děkuji. Mohu se u vás ještě domluvit na termínu na zaměření?');
    FakeModel::swap([ReplyTurns::call('Pokládka vinylu na 10 m² vyjde {claim:1}.', [['kind' => 'price', 'price_item_id' => $item, 'quantity' => 10]], 'call_second', stands: false), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);
    $cards = newerCards($company);
    expect(array_column($cards, 'status'))->toBe(['withdrawn', 'pending'])
        ->and(newerTemplates($company, $room))->toBe([ReplyPendingTemplate::NAME])
        ->and(array_column(Turns::all($company), 'state'))->toBe(['done', 'done']);

    Proposals::answer($company, Proposals::tradesman($company), $cards[1]['id'], ['decision' => 'decline']);
    Turns::drainEvents();

    expect(newerTemplates($company, $room))->toBe([ReplyPendingTemplate::NAME, PrincipalWillReplyTemplate::NAME]);
});

it('„mluvím jen já“ zastaví starší odpověď ve frontě: její karta novější čekající kartu nenahradí, čekají obě', function () {
    Outbound::at('2026-11-03 10:00');
    $company = Companies::create('Hájek podlahy');
    $item = PriceList::confirmedItem($company);
    $room = (string) Rooms::sms($company, NEWER_CARD_PHONE, 'A kdy byste mohli přijet?')->roomId;
    FakeModel::swap([ReplyTurns::call('Pošlete mi prosím fotku podlahy.', [], 'call_first'), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);
    Rooms::sms($company, NEWER_CARD_PHONE, 'Kolik stojí vinyl na 12 m²?');
    FakeModel::swap([ReplyTurns::call('Pokládka vinylu na 12 m² vyjde {claim:1}.', [['kind' => 'price', 'price_item_id' => $item, 'quantity' => 12]], 'call_second'), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);

    Outbound::silent($company, (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room)));
    Outbound::dispatch('2026-11-03 10:02');
    Turns::drainEvents();

    $cards = newerCards($company);
    expect(array_column($cards, 'status'))->toBe(['pending', 'pending'])
        ->and(array_column($cards, 'supersedes_id'))->toBe([null, null])
        ->and(array_column($cards, 'body'))->toContain('Pošlete mi prosím fotku podlahy.');
});

it('souběh: starou kartu řemeslník mezitím schválil, nahrazení založí novou bez předchůdce a klíč zůstane jednomu příkazu', function () {
    $company = Companies::create('Hájek instalatérství');
    newerSilentRoom($company);
    $old = Proposals::load($company, newerCards($company)[0]['id']);
    Proposals::answer($company, Proposals::tradesman($company), $old->id, ['decision' => 'approve']);
    $actor = Actor::assistant($company->id);
    $replacement = new RaiseProposal('approval', 'room', $old->subject_id, $old->payload, 'test:newer-race', about: About::card());
    $supersede = fn (bool $raise) => app(Actions::class)->run($actor, new SupersedeProposal($old->id, $replacement, $raise), 'test:newer-race'.($raise ? '' : ':question'));

    $raised = $supersede(true);
    $again = $supersede(true);

    $cards = collect(newerCards($company))->keyBy('id');
    $new = $cards->except($old->id)->sole();
    expect($raised->ok())->toBeTrue()
        ->and($new['status'])->toBe('pending')
        ->and($new['supersedes_id'])->toBeNull()
        ->and($again->data['proposal_id'] ?? null)->toBe($new['id'])
        ->and(app(SupersedingApproval::class)->raised($actor, 'test:newer-race')?->data['proposal_id'] ?? null)->toBe($new['id'])
        ->and($supersede(false)->rejectionCode(''))->toBe('already_decided');
});

it('zpráva, kterou zahajuje řemeslník, čekající kartu odpovědi nenahradí: vznikne vedle ní', function () {
    $company = Companies::create('Hájek instalatérství');
    [$room] = newerSilentRoom($company);
    $call = CustomerReplyCommand::call(InitiatedBy::Tradesman, ['text' => 'Dobrý den, ozývám se.'], null);
    $card = new RaiseProposal('approval', 'room', $room, ['text' => 'Poslat zákazníkovi zprávu?', 'command' => ['type' => $call->name, 'input' => $call->input]], 'test:newer-tradesman', about: About::card());

    $raised = CompanyContext::run($company->id, fn () => app(SupersedingApproval::class)->raise(Actor::assistant($company->id), $card));

    expect($raised->ok())->toBeTrue()
        ->and(array_column(newerCards($company), 'status'))->toBe(['pending', 'pending'])
        ->and(array_column(newerCards($company), 'supersedes_id'))->toBe([null, null]);
});

it('samotné předání rovnou: waiting_reply_stands false čekající odpověď stáhne, true ji nechá čekat (review #2041 S1)', function (bool $stands, string $status) {
    $company = Companies::create('Hájek podlahy');
    [$room] = newerPriceRoom($company, 'A dáte mi na to slevu?');
    $handoff = [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 2000, 'quote_id' => null]];
    FakeModel::swap([ReplyTurns::call('Zeptám se.', $handoff, 'call_second', stands: $stands)]);

    Turns::run($company, $room);
    Turns::drainEvents();

    expect(newerTemplates($company, $room))->toContain(HandoffTemplate::NAME)
        ->and(array_column(newerCards($company), 'status'))->toBe([$status]);
})->with(['neplatí' => [false, 'withdrawn'], 'platí' => [true, 'pending']]);

it('odpověď na kartu, při které čekající odpověď platí: nová karta vznikne vedle bez nahrazení (review #2041 S2)', function () {
    $company = Companies::create('Hájek instalatérství');
    [$room] = newerSilentRoom($company);
    FakeModel::swap([ReplyTurns::call('Na shledanou.', [], 'call_second', stands: true), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    $cards = newerCards($company);
    expect(array_column($cards, 'status'))->toBe(['pending', 'pending'])
        ->and(array_column($cards, 'supersedes_id'))->toBe([null, null])
        ->and(array_column($cards, 'body'))->toBe(['Pošlete mi prosím fotku baterie.', 'Na shledanou.']);
});

it('odpověď na kartu bez rozhodnutí o čekající odpovědi: chyba nástroje, nová karta nevznikne a stará čeká (review #2041 S2)', function () {
    $company = Companies::create('Hájek instalatérství');
    [$room] = newerSilentRoom($company);
    $model = FakeModel::swap([ReplyTurns::call('Na shledanou.', [], 'call_second'), Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);

    Turns::run($company, $room);

    expect(ReplyTurns::results($model)[0][0])->toBe(WaitingReplyStands::MISSING)
        ->and(array_column(newerCards($company), 'status'))->toBe(['pending']);
});
