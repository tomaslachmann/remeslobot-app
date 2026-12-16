<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\LookupTool;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Invariant odchozí zprávy v režimu zákazník (#216, návrh §1.3), řádky, které jinde test neměly:
 * obnova se záznamem jiné verze formátu, strop s podržením a opakováním, text mimo nástroj, původ
 * zprávy z kódu a jedno volání nástroje na odpověď. Ostatní řádky tabulky testují soubory
 * vyjmenované v popisu PR (ReplyCustomer*, CustomerForcedAnswer, ReplyCard, SilentReplyCard, HandoffOrigin,
 * TurnFallback, follow-upy). Model je fake.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
});

afterEach(function () {
    Turns::repairInserts();
    HoldTurns::repair();
});

/** @return list<string> těla odchozích zpráv místnosti */
function invariantBodies(Company $company, string $room): array
{
    return array_column(Turns::outbound($company, $room), 'body');
}

it('obnova tahu se záznamem volání jiné verze formátu skončí zálohou: jedna šablona předání, předání řemeslníkovi, model se nevolá', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([Reply::withToolCall('lookup', [], id: 'call_lookup'), Reply::withText('Tohle se nezavolá.')]);
    LookupTool::$crashes = 1;
    expect(fn () => Turns::run($a, $room))->toThrow(RuntimeException::class);

    // Mezitím nasazený kód zná jinou verzi kanonického formátu (#102).
    DB::connection(Connections::OWNER)->update("update model_calls set request = jsonb_set(request, '{format_version}', '0')");
    Turns::run($a, $room);
    [$turn] = Turns::all($a);

    expect($model->prompts())->toHaveCount(1)
        ->and($turn->state)->toBe('failed')
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'unrecoverable_record', customerNotified: true, pendingTools: [
            ['reply_seq' => 1, 'tool_index' => 0, 'tool_name' => 'lookup'],
        ])])
        ->and(invariantBodies($a, $room))->toHaveCount(1)
        ->and(invariantBodies($a, $room)[0])->toEndWith(ReplyTurns::HANDOFF_TEXT);
});

it('čtení, podržení termínu, odpověď a jedno opakování po nálezu kontroly se vejdou do stropu a zákazník dostane jednu zprávu', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    $room = HoldTurns::room($scene);
    $reads = array_map(
        fn (int $i) => Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-10', 'to' => '2026-11-13'], id: "call_slots_{$i}"),
        range(1, 4),
    );
    $model = FakeModel::swap([
        ...$reads,
        HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId)),
        ReplyTurns::call('Přijedu zítra.'), ReplyTurns::checkFinds('Přijedu zítra'),
        ReplyTurns::call('Středu v 9:00 jsem podržela, řemeslník ji ještě potvrdí.', [], 'call_second'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($scene->company, $room);

    // Čtyři čtení a podržení vyčerpají pět volání ostatních nástrojů; odpověď ani opakování se nepočítají.
    expect($model->remaining())->toBe(0)
        ->and(HoldTurns::appointments($scene))->toHaveCount(1)
        ->and(invariantBodies($scene->company, $room))->toHaveCount(1)
        ->and(invariantBodies($scene->company, $room)[0])->toEndWith('Středu v 9:00 jsem podržela, řemeslník ji ještě potvrdí.')
        ->and(Turns::all($scene->company)[0]->state)->toBe('done')
        ->and(Turns::handoffs($scene->company))->toBe([])
        ->and($model->prompts()[0]->parallelToolCalls)->toBeFalse();
});

it('text modelu mimo nástroj zákazníkovi neodejde a zůstane jen v záznamu volání tahu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    FakeModel::swap([Reply::withText('Přijedu zítra v devět.'), ReplyTurns::forcedFails()]);

    Turns::run($a, $room);
    $recorded = DB::connection(Connections::RETENTION)->table('model_calls')->pluck('response')->implode(' ');

    expect(invariantBodies($a, $room))->toHaveCount(1)
        ->and(invariantBodies($a, $room)[0])->toEndWith(ReplyTurns::HANDOFF_TEXT)->not->toContain('Přijedu zítra')
        ->and(Turns::steps($a))->toContain('model_reply')
        ->and($recorded)->toContain('Přijedu zítra v devět.');
});

it('původ zprávy dá kód, ne argument modelu: volání reply_customer s „initiated_by“ port odmítne a odejde jen zpráva s původem z kódu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    FakeModel::swap([
        Reply::withToolCall(ReplyCustomerTool::NAME, ['text' => 'Kde to je?', 'claims' => [], 'channel' => null, 'waiting_reply_stands' => null, 'initiated_by' => 'tradesman'], id: 'call_forged'),
        ReplyTurns::call('Kde to je?'),
        ReplyTurns::checkPasses(),
    ]);

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class, 'initiated_by')
        ->and(invariantBodies($a, $room))->toBe([]);

    Turns::run($a, $room);
    $sent = CompanyContext::run($a->id, fn () => DB::table('room_messages')->where('room_id', $room)->where('direction', 'outbound')->sole());

    expect($sent->body)->toEndWith('Kde to je?')
        ->and($sent->initiated_by)->toBe('reply');
});
