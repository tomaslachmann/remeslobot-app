<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\FollowUp\LeftWaiting\PrincipalWillReplyTemplate;
use App\Domain\Assistant\Gate\SilentCustomer\SilentModeQuestion;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Replies\ReplyPendingTemplate;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Company\Company;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\ReplyMode;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\SpokenTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * „Mluvím jen já“ zapnuté, zatímco zpráva tahu zákazníka čeká minutu na vrácení (#1175, rozhodnutí 1 v #182): dispečer ji
 * stáhne a u odpovědi se stažení chová jako krok brány `silent_customer` (#1071). Odpověď jde řemeslníkovi jako tatáž
 * karta `customer_reply` z téhož tahu i s tvrzeními volání (#630, #714) a zákazník dostane šablonu předání. Šablona
 * „ověřím a ozvu se“ ke kartě, která z tahu už je, dá jen šablonu předání. Bez karty předání neodejde. Karta schválená po
 * vypnutí režimu odejde jako odpověď (rozhodnutí 2 v #182) a tvrzení se při schválení znovu ověří; zamítnutá už „ozve se
 * vám sám“ nepošle. Šev 3: tah s fake modelem nad skutečným
 * režimem zákazník. Tah zapisuje vlastním spojením, proto čistá databáze.
 */

uses(CleanDatabase::class);

const SILENT_QUEUED_REPLY = 'Pošlete mi prosím fotku baterie.';

const SILENT_QUEUED_PRICE = 'Pokládka vinylu na 12 m² vyjde orientačně 4–5 tisíc.';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    PriceList::acceptSignatures();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    GrantedAreas::install(false);
    Turns::startAt(Outbound::at('2026-11-03 10:00'));
    $this->company = Companies::create('Hájek instalatérství');
    $this->room = ReplyTurns::room($this->company);
    // Konzumenti začínají od nasazení: kurzor se založí dřív, než vznikne karta.
    Turns::drainEvents();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Tah odpoví mimo režim, řemeslník zapne „mluvím jen já“ a dispečer převezme zralou zprávu. */
function silentAfterQueued(mixed $test, array $replies): void
{
    FakeModel::swap($replies);
    Turns::run($test->company, $test->room);
    Outbound::silent($test->company, silentQueuedPerson($test->company, $test->room));
    Outbound::dispatch('2026-11-03 10:02');
    Turns::drainEvents();
}

/** Odpověď s cenou z ceníku; vrátí volání modelu. */
function silentQueuedPriceReply(Company $company): array
{
    $item = PriceList::confirmedItem($company);

    return [ReplyTurns::call('Pokládka vinylu na 12 m² vyjde orientačně {claim:1}.', [['kind' => 'price', 'price_item_id' => $item, 'quantity' => 12]]), ReplyTurns::checkPasses()];
}

function silentQueuedPerson(Company $company, string $room): string
{
    return (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room));
}

/** @return list<object> karty schválení firmy od nejstarší */
function silentQueuedCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->get()->all());
}

/** @return list<array{body: string, template: string|null, status: string, status_reason: string|null, initiated_by: string}> */
function silentQueuedOutbound(Company $company, string $room): array
{
    return CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $room)->where('direction', 'outbound')
        ->orderBy('created_at')->orderBy('id')->get(['body', 'template', 'status', 'status_reason', 'initiated_by'])->map(fn (object $m) => (array) $m)->all());
}

/** Otázka dispečera nad zprávou s textem `$body` ještě jednou, jako po pádu konzumenta. */
function silentQueuedAskAgain(Company $company, string $body): void
{
    CompanyContext::run($company->id, fn () => app(SilentModeQuestion::class)->ask(RoomMessage::query()->where('body', $body)->firstOrFail(), 1, 'silent_mode', null));
}

it('odpověď čekající ve frontě neodejde: řemeslník má tutéž kartu z tahu, zákazník šablonu předání, i po druhém zpracování', function () {
    silentAfterQueued($this, [ReplyTurns::call(SILENT_QUEUED_REPLY), ReplyTurns::checkPasses()]);
    silentQueuedAskAgain($this->company, SILENT_QUEUED_REPLY);
    [$card] = silentQueuedCards($this->company);
    $payload = json_decode($card->payload, true);
    [$turn] = Turns::all($this->company);

    expect(silentQueuedOutbound($this->company, $this->room))->toBe([
        ['body' => SILENT_QUEUED_REPLY, 'template' => null, 'status' => 'withdrawn', 'status_reason' => 'silent_mode', 'initiated_by' => 'reply'],
        ['body' => ReplyTurns::HANDOFF_TEXT, 'template' => HandoffTemplate::NAME, 'status' => 'queued', 'status_reason' => null, 'initiated_by' => 'handoff'],
    ])
        ->and(silentQueuedCards($this->company))->toHaveCount(1)
        ->and($payload['text'])->toBe('Zákazníkovi bych odpověděla takhle. Můžu to poslat?')
        ->and($payload['command']['type'])->toBe('customer_reply')
        ->and($payload['command']['input']['reply'])->toEqual(['text' => SILENT_QUEUED_REPLY, 'draft' => SILENT_QUEUED_REPLY, 'claims' => []])
        ->and($payload['command']['input']['initiated_by'])->toBe('reply')
        ->and($card->turn_id)->toBe($turn->id)
        ->and($card->tool_call_id)->toBe('call_reply')
        ->and(Turns::handoffs($this->company))->toBe([]);
});

it('odpověď s cenou, která odešla s povolenou oblastí: karta nese tvrzení a po schválení cenu ověří a pošle', function () {
    GrantedAreas::install(true);
    silentAfterQueued($this, silentQueuedPriceReply($this->company));
    [$card] = silentQueuedCards($this->company);
    $reply = json_decode($card->payload, true)['command']['input']['reply'];
    CompanyActions::run($this->company, new SetReplyMode(silentQueuedPerson($this->company, $this->room), ReplyMode::Normal));

    Proposals::answer($this->company, Proposals::tradesman($this->company), $card->id, ['decision' => 'approve']);
    Turns::drainEvents();
    $sent = silentQueuedOutbound($this->company, $this->room);

    expect($reply['text'])->toBe(SILENT_QUEUED_PRICE)
        ->and($reply['draft'])->toBe('Pokládka vinylu na 12 m² vyjde orientačně {claim:1}.')
        ->and($reply['claims'])->toHaveCount(1)
        ->and($reply['claims'][0]['kind'])->toBe('price')
        ->and(Proposals::load($this->company, $card->id)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(array_column($sent, 'body'))->toBe([SILENT_QUEUED_PRICE, ReplyTurns::HANDOFF_TEXT, SILENT_QUEUED_PRICE])
        ->and($sent[2]['initiated_by'])->toBe('reply');
});

it('šablona „ověřím a ozvu se“ ke kartě z tahu: zákazník dostane jen šablonu předání, druhá karta nevznikne', function () {
    silentAfterQueued($this, silentQueuedPriceReply($this->company));

    expect(silentQueuedOutbound($this->company, $this->room))->toBe([
        ['body' => ReplyTurns::PENDING_TEXT, 'template' => ReplyPendingTemplate::NAME, 'status' => 'withdrawn', 'status_reason' => 'silent_mode', 'initiated_by' => 'reply_pending'],
        ['body' => ReplyTurns::HANDOFF_TEXT, 'template' => HandoffTemplate::NAME, 'status' => 'queued', 'status_reason' => null, 'initiated_by' => 'handoff'],
    ])
        ->and(silentQueuedCards($this->company))->toHaveCount(1)
        ->and(json_decode(silentQueuedCards($this->company)[0]->payload, true)['command']['input']['reply']['text'])->toBe(SILENT_QUEUED_PRICE);
});

it('stažená nabídka času uloží na kartu interní slot_id a po schválení odejde stejný čas', function () {
    GrantedAreas::install(true);
    $scene = Appointments::scene($this->company);
    $slot = app(Script::class)->for($this->company->id, $scene->customerId, 'sms', Appointments::at('2026-11-03 10:00'))->slots[0];
    $draft = 'Můžu vám nabídnout {claim:1}.';
    $text = 'Můžu vám nabídnout '.SpokenTime::on($slot->during->start, $this->company->timezone).'.';
    silentAfterQueued($this, [ReplyTurns::call($draft, [['kind' => 'slot', 'id' => $slot->id]]), ReplyTurns::checkPasses()]);
    [$card] = silentQueuedCards($this->company);
    $reply = json_decode($card->payload, true, flags: JSON_THROW_ON_ERROR)['command']['input']['reply'];
    CompanyActions::run($this->company, new SetReplyMode($scene->customerId, ReplyMode::Normal));

    Proposals::answer($this->company, $scene->workerId, $card->id, ['decision' => 'approve']);
    Turns::drainEvents();
    $sent = silentQueuedOutbound($this->company, $this->room);

    expect($reply)->toEqual(['text' => $text, 'draft' => $draft, 'claims' => [['kind' => 'slot', 'slot_id' => $slot->id]]])
        ->and(Proposals::load($this->company, $card->id)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(array_column($sent, 'body'))->toBe([$text, ReplyTurns::HANDOFF_TEXT, $text])
        ->and($sent[2]['status'])->toBe('queued')
        ->and($sent[2]['initiated_by'])->toBe('reply');
});

it('cena se po vzniku karty změnila: schválení tvrzení znovu ověří a nic neodejde', function () {
    GrantedAreas::install(true);
    $item = PriceList::confirmedItem($this->company);
    silentAfterQueued($this, [ReplyTurns::call('Pokládka vinylu na 12 m² vyjde orientačně {claim:1}.', [['kind' => 'price', 'price_item_id' => $item, 'quantity' => 12]]), ReplyTurns::checkPasses()]);
    $card = silentQueuedCards($this->company)[0]->id;
    expect(PriceList::changePrice($this->company, $item, 90000)->ok())->toBeTrue();
    CompanyActions::run($this->company, new SetReplyMode(silentQueuedPerson($this->company, $this->room), ReplyMode::Normal));

    Proposals::answer($this->company, Proposals::tradesman($this->company), $card, ['decision' => 'approve']);
    Turns::drainEvents();
    $settled = CompanyContext::run($this->company->id, fn () => AssistantStep::query()->where('proposal_id', $card)->where('kind', 'discarded')->first());

    expect(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and($settled?->result['reason'])->toBe(ReplyClaims::CHANGED)
        ->and(array_column(silentQueuedOutbound($this->company, $this->room), 'body'))->toBe([SILENT_QUEUED_PRICE, ReplyTurns::HANDOFF_TEXT]);
});

it('volání odpovědi nejde obnovit: karta nevznikne a zákazník nedostane ani předání', function () {
    FakeModel::swap([ReplyTurns::call(SILENT_QUEUED_REPLY), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $this->room);
    // Záznam volání modelu mezitím zmizel (retence, výmaz).
    DB::connection(Connections::RETENTION)->table('model_calls')->delete();
    Outbound::silent($this->company, silentQueuedPerson($this->company, $this->room));
    Outbound::dispatch('2026-11-03 10:02');
    Turns::drainEvents();

    expect(silentQueuedOutbound($this->company, $this->room))->toBe([
        ['body' => SILENT_QUEUED_REPLY, 'template' => null, 'status' => 'withdrawn', 'status_reason' => 'silent_mode', 'initiated_by' => 'reply'],
    ])
        ->and(silentQueuedCards($this->company))->toBe([]);
});

it('karta schválená po vypnutí režimu odejde zákazníkovi jako odpověď', function () {
    silentAfterQueued($this, [ReplyTurns::call(SILENT_QUEUED_REPLY), ReplyTurns::checkPasses()]);
    $card = silentQueuedCards($this->company)[0]->id;
    CompanyActions::run($this->company, new SetReplyMode(silentQueuedPerson($this->company, $this->room), ReplyMode::Normal));

    Proposals::answer($this->company, Proposals::tradesman($this->company), $card, ['decision' => 'approve']);
    Turns::drainEvents();
    $sent = silentQueuedOutbound($this->company, $this->room);

    expect(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(array_column($sent, 'body'))->toBe([SILENT_QUEUED_REPLY, ReplyTurns::HANDOFF_TEXT, SILENT_QUEUED_REPLY])
        ->and($sent[2]['initiated_by'])->toBe('reply')
        ->and($sent[2]['status'])->toBe('queued');
});

it('zamítnutá karta už „ozve se vám sám“ nepošle: šablonu předání zákazník dostal', function () {
    silentAfterQueued($this, [ReplyTurns::call(SILENT_QUEUED_REPLY), ReplyTurns::checkPasses()]);
    $card = silentQueuedCards($this->company)[0]->id;
    // Mimo režim by „ozve se vám sám“ ven smělo: zastaví ho jen to, že předání pod klíčem tahu už odešlo.
    CompanyActions::run($this->company, new SetReplyMode(silentQueuedPerson($this->company, $this->room), ReplyMode::Normal));

    Proposals::answer($this->company, Proposals::tradesman($this->company), $card, ['decision' => 'decline']);
    Turns::drainEvents();

    expect(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Declined)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('room_messages')->where('template', PrincipalWillReplyTemplate::NAME)->count()))->toBe(0);
});
