<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Assistant\Tools\ConfirmOfferedTime\ConfirmOfferedTimeTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;

/*
 * Zákazník potvrdí nabídnutý čas odpovědí v rozhovoru (#1083, zakladatel 15. 11. 2026: „Odpovědí v rozhovoru
 * (Recommended)“): na jasné „ano“ zavolá Bára `confirm_offered_time` a termín, jehož čas řemeslník sám schválil, je
 * domluvený; řemeslník dostane zprávu. Jestli zákazník souhlasí, posoudí model, tady fake. Přes šev: tah zákazníka
 * s fake modelem, konzumenti událostí. „Teď“ je pondělí 9. 11. 2026 10:00, nabídnutý čas čtvrtek 12. 11. 9:00.
 */
uses(CleanDatabase::class);

const OFFERED_AT = '2026-11-12T09:00:00+01:00';

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    $this->room = HoldTurns::room($this->scene);
    GrantedAreas::install(false);
});

afterEach(fn () => Turns::repairInserts());

/** Podržení zákazníka, které řemeslník přesunul na čtvrtek 9:00 (jako po „Jiném čase“, #1073): čeká na zákazníka. */
function offeredByTradesman(Appointments $scene): string
{
    $id = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($scene->propose($scene->tradesman(), $id, Appointments::slot('2026-11-12 09:00')));
    HoldTurns::consumers();

    return $id;
}

/** Tah zákazníka, ve kterém Bára zavolá `confirm_offered_time` se začátkem `$startsAt`; vrátí výstup volání. */
function acceptedInTurn(mixed $test, mixed $startsAt = OFFERED_AT): ToolOutcome
{
    FakeModel::swap([Reply::withToolCall(ConfirmOfferedTimeTool::NAME, ['starts_at' => $startsAt], id: 'call_accept'), Reply::withText('Hotovo.')]);
    Turns::run($test->scene->company, $test->room);
    HoldTurns::consumers();

    return RecordingDecision::output('call_accept');
}

/** @return list<string> zprávy řemeslníkovi z tahu (subjekt místnost), že je termín domluvený */
function acceptedNotices(mixed $test): array
{
    return CompanyContext::run($test->scene->company->id, fn () => Proposal::query()->where('type', 'notice')->where('subject_type', 'room')->orderBy('created_at')->get()
        ->map(fn (Proposal $notice) => $notice->payload['text'])->all());
}

it('na „ano“ zákazníka Bára potvrdí čas, který řemeslník sám schválil: domluveno a řemeslník dostane jednu zprávu', function (bool $granted) {
    GrantedAreas::install($granted, onlyFor: $this->scene->customerId);
    $id = offeredByTradesman($this->scene);

    $result = acceptedInTurn($this);

    expect(Turns::steps($this->scene->company))->toContain('gate_decision:'.($granted ? 'execute_and_notify' : 'execute'))
        ->and($result->isError)->toBeFalse()
        ->and($result->text)->toStartWith(ConfirmOfferedTimeTool::AGREED)
        ->and(HoldTurns::facts($result))->toBe(['appointment_id' => $id, 'state' => 'agreed'])
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and(acceptedNotices($this))->toHaveCount(1)
        ->and($result->proposalId)->not->toBeNull();
})->with(['bez povolení oblasti' => false, 's povolením oblasti' => true]);

it('podržení čekající na řemeslníka Bára na „ano“ zákazníka nepotvrdí', function () {
    $id = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-12 09:00'));

    $result = acceptedInTurn($this);

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toBe(ConfirmOfferedTimeTool::NOT_OFFERED)
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(acceptedNotices($this))->toBe([]);
});

it('čas, který řemeslník neschválil, Bára nepotvrdí, i když čeká na zákazníka', function () {
    GrantedAreas::install(true, onlyFor: $this->scene->customerId);
    $id = $this->scene->held($this->scene->assistant(), Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($this->scene->propose(GateCeiling::under($this->scene->assistant(), ProposeAppointmentTime::class, $this->scene->customerId), $id, Appointments::slot('2026-11-12 09:00')));
    GrantedAreas::install(false);

    $result = acceptedInTurn($this);

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toBe(ConfirmOfferedTimeTool::NOT_OFFERED)
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and(acceptedNotices($this))->toBe([]);
});

it('nabídku jiného zákazníka ve stejném čase Bára v této místnosti nenajde', function () {
    $id = offeredByTradesman($this->scene->otherCustomer());

    $result = acceptedInTurn($this);

    expect($result->text)->toBe(ConfirmOfferedTimeTool::NOT_OFFERED)
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer);
});

it('zákazník řekl ano jinému času, než na který nabídka teď čeká: nic se nepotvrdí', function (string $startsAt, string $text) {
    $id = offeredByTradesman($this->scene);

    $result = acceptedInTurn($this, $startsAt);

    expect($result->text)->toBe($text)
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and(acceptedNotices($this))->toBe([]);
})->with([
    'jiný začátek' => ['2026-11-12T10:00:00+01:00', ConfirmOfferedTimeTool::NOT_OFFERED],
    'čas bez posunu' => ['2026-11-12 09:00', ConfirmOfferedTimeTool::INVALID_TIME],
]);

it('obnovený tah po pádu před zprávou řemeslníkovi: termín zůstane domluvený a zpráva vznikne jednou', function () {
    $id = offeredByTradesman($this->scene);
    FakeModel::swap([Reply::withToolCall(ConfirmOfferedTimeTool::NAME, ['starts_at' => OFFERED_AT], id: 'call_accept'), Reply::withText('Hotovo.')]);
    Turns::breakInserts('proposals');

    expect(fn () => Turns::run($this->scene->company, $this->room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    RecordingDecision::forget();
    Turns::run($this->scene->company, $this->room);
    $result = RecordingDecision::output('call_accept');

    expect($result->text)->toStartWith(ConfirmOfferedTimeTool::AGREED)
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and(acceptedNotices($this))->toHaveCount(1);
});
