<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\FollowUp\LeftWaiting\PrincipalWillReplyTemplate;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\ReplyMode;
use App\Domain\Proposals\SettlementOutcome;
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
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * „Mluvím jen já“ zapnuté, zatímco odpověď tahu čeká minutu na vrácení (#1175, rozhodnutí 1 v #182): dispečer ji
 * stáhne a stažení se chová jako krok brány `silent_customer` (#1071): odpověď jde řemeslníkovi jako karta
 * `customer_reply` z téhož tahu a zákazník dostane šablonu předání. Karta schválená po vypnutí režimu odejde jako
 * odpověď (rozhodnutí 2 v #182); zamítnutá už „ozve se vám sám“ nepošle, předání zákazník dostal. Šev 3: tah
 * s fake modelem nad skutečným režimem zákazník. Tah zapisuje vlastním spojením, proto čistá databáze.
 */

uses(CleanDatabase::class);

const SILENT_QUEUED_REPLY = 'Pošlete mi prosím fotku baterie.';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    PriceList::acceptSignatures();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    GrantedAreas::install(false);
    Outbound::at('2026-11-03 10:00');
    $this->company = Companies::create('Hájek instalatérství');
    $this->room = ReplyTurns::room($this->company);
    // Konzumenti začínají od nasazení: kurzor se založí dřív, než vznikne karta.
    Turns::drainEvents();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Tah odpoví mimo režim, řemeslník zapne „mluvím jen já“ a dispečer převezme zralou odpověď; vrátí ID karty. */
function silentAfterQueued(mixed $test): string
{
    FakeModel::swap([ReplyTurns::call(SILENT_QUEUED_REPLY), ReplyTurns::checkPasses()]);
    Turns::run($test->company, $test->room);
    Outbound::silent($test->company, silentQueuedPerson($test->company, $test->room));
    Outbound::dispatch('2026-11-03 10:02');
    Turns::drainEvents();

    return CompanyContext::run($test->company->id, fn () => (string) DB::table('proposals')->where('type', 'approval')->value('id'));
}

function silentQueuedPerson(Company $company, string $room): string
{
    return (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room));
}

/** @return list<array{body: string, template: string|null, status: string, status_reason: string|null, initiated_by: string}> */
function silentQueuedOutbound(Company $company, string $room): array
{
    return CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $room)->where('direction', 'outbound')
        ->orderBy('created_at')->orderBy('id')->get(['body', 'template', 'status', 'status_reason', 'initiated_by'])->map(fn (object $m) => (array) $m)->all());
}

it('odpověď čekající ve frontě neodejde: řemeslník má kartu z tahu, zákazník šablonu předání', function () {
    $card = silentAfterQueued($this);
    $proposal = Proposals::load($this->company, $card);
    [$turn] = Turns::all($this->company);

    expect(silentQueuedOutbound($this->company, $this->room))->toBe([
        ['body' => SILENT_QUEUED_REPLY, 'template' => null, 'status' => 'withdrawn', 'status_reason' => 'silent_mode', 'initiated_by' => 'reply'],
        ['body' => ReplyTurns::HANDOFF_TEXT, 'template' => HandoffTemplate::NAME, 'status' => 'queued', 'status_reason' => null, 'initiated_by' => 'handoff'],
    ])
        ->and($proposal->payload['command']['type'])->toBe('customer_reply')
        ->and($proposal->payload['command']['input']['reply'])->toBe(['text' => SILENT_QUEUED_REPLY])
        ->and($proposal->payload['command']['input']['initiated_by'])->toBe('reply')
        ->and($proposal->turn_id)->toBe($turn->id)
        ->and(Turns::handoffs($this->company))->toBe([]);
});

it('karta schválená po vypnutí režimu odejde zákazníkovi jako odpověď', function () {
    $card = silentAfterQueued($this);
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
    $card = silentAfterQueued($this);

    Proposals::answer($this->company, Proposals::tradesman($this->company), $card, ['decision' => 'decline']);
    Turns::drainEvents();

    expect(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Declined)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('room_messages')->where('template', PrincipalWillReplyTemplate::NAME)->count()))->toBe(0);
});
