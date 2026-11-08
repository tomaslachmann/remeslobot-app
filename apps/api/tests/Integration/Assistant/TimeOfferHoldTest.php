<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Appointments\Offers\RecordTimeOffers;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Slot\SlotClaim;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Nabídnutý čas jde podržet, dokud je volný (#714). Zakladatel 8. 11. 2026: „Dokud je volný
 * (Recommended)“ a „Do večera před termínem (Recommended)“. Nabídka je z pondělí 9. 11. 2026 10:00,
 * běžná lhůta z ní je úterý 10. 11. 12:00.
 */

uses(CleanDatabase::class);

const OFFERED_WEDNESDAY = '2026-11-11 08:00';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    // Tah bere „teď“ z hodin databáze, které `travelTo` neposune; volné časy na něm závisí.
    app()->extend(Script::class, fn (Script $script) => new readonly class($script) implements Script
    {
        public function __construct(private Script $script) {}

        public function for(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): ScriptContent
        {
            return $this->script->for($companyId, $personId, $channel, Appointments::at('2026-11-09 10:00'));
        }

        public function forApproval(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): ScriptContent
        {
            return $this->script->forApproval($companyId, $personId, $channel, $now);
        }
    });
});

afterEach(fn () => Turns::repairInserts());

function setMessageStatus(string $messageId, string $status): void
{
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $messageId)->update(['status' => $status]);
}

/** Bára nabídla `$during` člověku `$personId` zprávou ve stavu `$status`; vrátí ID zprávy. */
function offerTime(Appointments $scene, TimeRange $during, string $status = 'sent', ?string $personId = null): string
{
    $message = RecordingOutbound::write($scene->company, HoldTurns::room($scene));
    setMessageStatus($message, $status);
    CompanyActions::run($scene->company, new RecordTimeOffers($personId ?? $scene->customerId, $message, [[
        'worker_user_id' => $scene->workerId,
        'kind' => AppointmentKind::Survey->value,
        'starts_at' => $during->start->toIso8601String(),
        'ends_at' => $during->end->toIso8601String(),
    ]]));

    return $message;
}

function refusalCode(Appointments $scene, TimeRange $during): ?string
{
    return $scene->hold($scene->assistant(), $during)->data['code'] ?? null;
}

/** @return list<string> ID zpráv s nabídkami firmy scény */
function offeredMessages(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('time_offers')->pluck('message_id')->all());
}

it('čas nabídnutý v pondělí jde v úterý podržet, i když je podle běžné lhůty moc brzy', function () {
    $scene = Appointments::scene();
    $during = Appointments::slot(OFFERED_WEDNESDAY);
    offerTime($scene, $during);
    $this->travelTo(Appointments::at('2026-11-10 09:00'));

    $hold = $scene->hold($scene->assistant(), $during);

    expect($hold->ok())->toBeTrue()
        ->and($hold->data['state'])->toBe(AppointmentState::AwaitingTradesman->value)
        ->and(CarbonImmutable::parse($hold->data['hold_expires_at'])->equalTo(Appointments::at('2026-11-10 18:00')))->toBeTrue();
});

it('bez nabídky platí pro stejný čas dál běžná lhůta', function () {
    $scene = Appointments::scene();
    $this->travelTo(Appointments::at('2026-11-10 09:00'));

    expect(refusalCode($scene, Appointments::slot(OFFERED_WEDNESDAY)))->toBe('before_hold_deadline');
});

it('nabídnutý čas platí i po běžné lhůtě z nabídky, dokud je volný: řemeslník má běžnou lhůtu od podržení', function () {
    $scene = Appointments::scene();
    $during = Appointments::slot('2026-11-13 08:00');
    offerTime($scene, $during);
    $this->travelTo(Appointments::at('2026-11-11 09:00'));

    $hold = $scene->hold($scene->assistant(), $during);

    expect(CarbonImmutable::parse($hold->data['hold_expires_at'])->equalTo(Appointments::at('2026-11-12 12:00')))->toBeTrue();
});

it('strop 18:00 den před termínem: do té doby projde, od té chvíle už ne', function (string $now, bool $passes) {
    $scene = Appointments::scene();
    $during = Appointments::slot(OFFERED_WEDNESDAY);
    offerTime($scene, $during);
    $this->travelTo(Appointments::at($now));

    $hold = $scene->hold($scene->assistant(), $during);

    expect($hold->ok())->toBe($passes);
    if ($passes) {
        expect(CarbonImmutable::parse($hold->data['hold_expires_at'])->equalTo(Appointments::at('2026-11-10 18:00')))->toBeTrue();
    } else {
        expect($hold->data['code'])->toBe('before_hold_deadline')
            ->and($hold->reason)->toContain('nestihne ověřit');
    }
})->with([
    'minuta před' => ['2026-11-10 17:59', true],
    'přesně v 18:00' => ['2026-11-10 18:00', false],
    'večer po ní' => ['2026-11-10 18:01', false],
]);

it('čas, který neprošel lhůtou ani v den nabídky, se nabídkou nezachrání', function () {
    $scene = Appointments::scene();
    $during = Appointments::slot('2026-11-10 09:00');
    offerTime($scene, $during);

    expect(refusalCode($scene, $during))->toBe('before_hold_deadline');
});

it('obsazený nabídnutý čas nejde podržet a Bára se to dozví s lidským důvodem', function () {
    $scene = Appointments::scene();
    $during = Appointments::slot(OFFERED_WEDNESDAY);
    offerTime($scene, $during);
    $scene->agreed($during);

    $hold = $scene->hold($scene->assistant(), $during);

    expect($hold->data['code'])->toBe('time_not_free')
        ->and($hold->reason)->toContain('už není');
});

it('čas v minulosti nejde podržet ani s nabídkou', function () {
    $scene = Appointments::scene();
    $during = Appointments::slot(OFFERED_WEDNESDAY);
    offerTime($scene, $during);
    $this->travelTo(Appointments::at('2026-11-12 09:00'));

    expect(refusalCode($scene, $during))->toBe('before_hold_deadline');
});

it('nabídka jinému zákazníkovi tomuhle neplatí', function () {
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    $during = Appointments::slot(OFFERED_WEDNESDAY);
    offerTime($other, $during);
    $this->travelTo(Appointments::at('2026-11-10 09:00'));

    expect(refusalCode($scene, $during))->toBe('before_hold_deadline');
});

it('nabídku jiné firmy firma nevidí a na cizí zprávu ji nezapíše', function () {
    $a = Appointments::scene();
    $b = Appointments::scene(Companies::create('Novák instalace'));
    $during = Appointments::slot(OFFERED_WEDNESDAY);
    $bMessage = offerTime($b, $during);
    $this->travelTo(Appointments::at('2026-11-10 09:00'));

    expect(refusalCode($a, $during))->toBe('before_hold_deadline')
        ->and(CompanyActions::count($a->company, 'time_offers'))->toBe(0)
        ->and(CompanyActions::count($b->company, 'time_offers'))->toBe(1)
        ->and(fn () => CompanyActions::run($a->company, new RecordTimeOffers($a->customerId, $bMessage, [[
            'worker_user_id' => $a->workerId,
            'kind' => AppointmentKind::Survey->value,
            'starts_at' => $during->start->toIso8601String(),
            'ends_at' => $during->end->toIso8601String(),
        ]])))->toThrow(QueryException::class);
});

it('nabídka ve zprávě, která neodešla, neplatí', function (string $status) {
    $scene = Appointments::scene();
    $during = Appointments::slot(OFFERED_WEDNESDAY);
    offerTime($scene, $during, $status);
    $this->travelTo(Appointments::at('2026-11-10 09:00'));

    expect(refusalCode($scene, $during))->toBe('before_hold_deadline');
})->with(['queued', 'undone', 'failed', 'withdrawn']);

it('strana zákazníka si nabídku sama nezapíše', function (Closure $actor) {
    $scene = Appointments::scene();
    $during = Appointments::slot(OFFERED_WEDNESDAY);
    $message = RecordingOutbound::write($scene->company, HoldTurns::room($scene));

    $result = CompanyActions::run($scene->company, new RecordTimeOffers($scene->customerId, $message, [[
        'worker_user_id' => $scene->workerId,
        'kind' => AppointmentKind::Survey->value,
        'starts_at' => $during->start->toIso8601String(),
        'ends_at' => $during->end->toIso8601String(),
    ]]), actor: $actor($scene));

    expect($result->ok())->toBeFalse()
        ->and(CompanyActions::count($scene->company, 'time_offers'))->toBe(0);
})->with([
    'zákazník přes odkaz' => [fn (Appointments $scene) => $scene->customer()],
    'parťák v rozhovoru se zákazníkem' => [fn (Appointments $scene) => $scene->assistant()],
]);

/** Bára v tahu nabídne první čas ze scénáře; vrátí ho jako ID a rozsah. */
function offerInTurn(Appointments $scene): array
{
    $room = HoldTurns::room($scene);
    $slot = app(Script::class)->for($scene->company->id, $scene->customerId, 'sms', Appointments::at('2026-11-09 10:00'))->slots[1];
    FakeModel::swap([ReplyTurns::call('Můžu {claim:1}.', [['kind' => 'slot', 'slot_id' => $slot->id]]), ReplyTurns::checkPasses()]);
    Turns::run($scene->company, $room);

    return [$room, $slot->during];
}

it('odpověď, která odešla sama, zapíše nabídku a po odeslání platí', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId, onlyType: SlotClaim::class);
    [$room, $during] = offerInTurn($scene);

    $message = offeredMessages($scene);
    $this->travelTo(Appointments::at('2026-11-10 09:00'));

    expect($message)->toHaveCount(1)
        ->and(refusalCode($scene, $during))->toBe('before_hold_deadline'); // zpráva ještě neodešla

    setMessageStatus($message[0], 'sent');

    expect($scene->hold($scene->assistant(), $during)->ok())->toBeTrue()
        ->and(Turns::outbound($scene->company, $room))->toHaveCount(1);
});

it('odpověď, kterou odchozí zprávy odmítly, nabídku nezapíše', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId, onlyType: SlotClaim::class);
    RecordingOutbound::reset();
    RecordingOutbound::$rejectWith = 'silent_mode';

    offerInTurn($scene);

    expect(offeredMessages($scene))->toBe([]);
});

it('karta nabídku nezapíše, až když ji řemeslník schválí a odejde', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    offerInTurn($scene);

    expect(offeredMessages($scene))->toBe([]);

    $card = CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->where('type', 'approval')->value('id'));
    Proposals::answer($scene->company, $scene->workerId, $card, ['decision' => 'approve']);
    app(EventConsumers::class)->run();

    expect(offeredMessages($scene))->toHaveCount(1);
});

it('zákazník v dalším tahu sáhne po čase, který mezitím obsadili: Bára dostane důvod a jiné volné časy', function (Closure $meanwhile, string $reason) {
    $scene = Appointments::scene();
    $during = Appointments::slot(OFFERED_WEDNESDAY);
    offerTime($scene, $during);
    $meanwhile($scene, $during);
    Rooms::sms($scene->company, '777123456', 'Středa v 8 super.');

    $outcome = HoldTurns::turn($scene, HoldTurns::input($during, $scene->jobId));

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toContain($reason)
        ->and(HoldTurns::freeSlots($outcome))->not->toBe([]);
})->with([
    'obsazený' => [fn (Appointments $scene, TimeRange $during) => $scene->agreed($during), 'už není'],
    'po večeru před termínem' => [fn () => test()->travelTo(Appointments::at('2026-11-10 19:00')), 'nestihne ověřit'],
]);
