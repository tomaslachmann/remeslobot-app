<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Assistant\Tools\ConfirmOfferedTime\ConfirmOfferedTimeTool;
use App\Domain\Assistant\Tools\JobsUnderReview;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\AcceptedTime\AcceptedTimeClaim;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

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

/**
 * Tah zákazníka, ve kterém Bára zavolá `confirm_offered_time` se začátkem `$startsAt` a skončí textem: vynucená
 * odpověď (#1070) je mimo schéma, zákazník dostane šablonu předání. Vrátí výstup volání.
 */
function acceptedInTurn(mixed $test, mixed $startsAt = OFFERED_AT): ToolOutcome
{
    FakeModel::swap([Reply::withToolCall(ConfirmOfferedTimeTool::NAME, ['starts_at' => $startsAt], id: 'call_accept'), Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);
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

it('na „ano“ zákazníka Bára potvrdí čas, který řemeslník sám schválil, a svými slovy napíše, na kdy je domluveno: bez karty, řemeslník jednu zprávu', function (bool $granted) {
    GrantedAreas::install($granted, onlyFor: $this->scene->customerId);
    $id = offeredByTradesman($this->scene);
    FakeModel::swap([
        Reply::withToolCall(ConfirmOfferedTimeTool::NAME, ['starts_at' => OFFERED_AT], id: 'call_accept'),
        ReplyTurns::call('Výborně, máme domluveno {claim:1}.', [['kind' => AcceptedTimeClaim::NAME, 'appointment_id' => $id]]),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($this->scene->company, $this->room);
    HoldTurns::consumers();
    $result = RecordingDecision::output('call_accept');

    // Odpověď s tvrzením `accepted_time` je volná: odejde sama i s povolením oblasti, takže druhá zpráva řemeslníkovi
    // („odpověď odešla“) nevznikne; jedinou zprávu dává nástroj o domluvě.
    expect(Turns::steps($this->scene->company))->toContain('gate_decision:'.($granted ? 'execute_and_notify' : 'execute'))
        ->not->toContain('gate_decision:propose')
        ->and($result->isError)->toBeFalse()
        ->and($result->text)->toStartWith(ConfirmOfferedTimeTool::AGREED)
        ->and(HoldTurns::facts($result))->toBe(['appointment_id' => $id, 'state' => 'agreed'])
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and(acceptedNotices($this))->toHaveCount(1)
        ->and($result->proposalId)->not->toBeNull()
        ->and(RecordingDecision::output('call_reply')->isError)->toBeFalse()
        ->and(array_column(Turns::outbound($this->scene->company, $this->room), 'body'))->toBe(['Výborně, máme domluveno ve čtvrtek 12. listopadu v 9:00.'])
        ->and($this->scene->proposals('approval'))->toBe([]);
})->with(['bez povolení oblasti' => false, 's povolením oblasti' => true]);

it('po potvrzení a textovém konci dostane zákazník vynucenou odpověď s accepted_time: jedna zpráva, bez předání, řemeslník jednu zprávu', function () {
    $id = offeredByTradesman($this->scene);
    $model = FakeModel::swap([
        Reply::withToolCall(ConfirmOfferedTimeTool::NAME, ['starts_at' => OFFERED_AT], id: 'call_accept'),
        Reply::withText('Hotovo.'),
        ReplyTurns::forced('Máme domluveno {claim:1}.', [['kind' => AcceptedTimeClaim::NAME, 'appointment_id' => $id]]),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($this->scene->company, $this->room);
    HoldTurns::consumers();

    // Opora tvrzení je potvrzení z kroků celého tahu (#1070, §1.3): bez vynucení by zákazník dostal šablonu „ozvu se“.
    expect($model->remaining())->toBe(0)
        ->and(array_column(Turns::outbound($this->scene->company, $this->room), 'body'))->toBe(['Máme domluveno ve čtvrtek 12. listopadu v 9:00.'])
        ->and(Turns::handoffs($this->scene->company))->toBe([])
        ->and(acceptedNotices($this))->toHaveCount(1)
        ->and(array_column(Turns::all($this->scene->company), 'state'))->toBe(['done']);
});

it('tvrzení accepted_time o termínu, který Bára v tomto tahu nepotvrdila, nemá oporu: rada podle stavu a nic s ním neodejde', function (Closure $setup, string $advice) {
    [$replies, $appointment] = $setup($this);
    $sentBefore = count(Turns::outbound($this->scene->company, $this->room));
    $model = FakeModel::swap([
        ...$replies,
        fn () => ReplyTurns::call('Máme domluveno {claim:1}.', [['kind' => AcceptedTimeClaim::NAME, 'appointment_id' => $appointment()]]),
        ReplyTurns::call('Ozvu se vám.', [], 'call_second'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($this->scene->company, $this->room);
    [$text, $isError] = array_slice(ReplyTurns::results($model), -1)[0];

    expect($text)->toContain($advice)
        ->and($isError)->toBeTrue()
        ->and(array_slice(array_column(Turns::outbound($this->scene->company, $this->room), 'body'), $sentBefore))->toBe(['Ozvu se vám.'])
        ->and($this->scene->proposals('approval'))->toBe([]);
})->with([
    'domluvený jinou cestou' => [function (mixed $test): array {
        $id = $test->scene->agreed(Appointments::slot('2026-11-13 09:00'));
        HoldTurns::consumers();
        BlindFake::knows($id, 'termín domluvený v přípravě testu; v rozhovoru ho Bára má z výsledku get_job_details, test ten krok vynechává a hlídá, že ho tento tah nepotvrdil');

        return [[], fn () => $id];
    }, AcceptedTimeClaim::OTHER_APPOINTMENT],
    'v tahu potvrdila jiný termín' => [function (mixed $test): array {
        $id = $test->scene->agreed(Appointments::slot('2026-11-13 09:00'));
        HoldTurns::consumers();
        offeredByTradesman($test->scene);
        BlindFake::knows($id, 'termín domluvený v přípravě testu; v rozhovoru ho Bára má z výsledku get_job_details, test ten krok vynechává a hlídá, že ho tento tah nepotvrdil');

        return [[Reply::withToolCall(ConfirmOfferedTimeTool::NAME, ['starts_at' => OFFERED_AT], id: 'call_accept')], fn () => $id];
    }, AcceptedTimeClaim::OTHER_APPOINTMENT],
    'potvrdila v dřívějším tahu' => [function (mixed $test): array {
        $id = offeredByTradesman($test->scene);
        acceptedInTurn($test);
        Rooms::sms($test->scene->company, '777123456', 'A ještě jedna věc.');
        BlindFake::knows($id, 'termín z výsledku confirm_offered_time v dřívějším tahu téže vteřiny (čas testu stojí, paměť nástrojů první tah nepřehraje); test hlídá, že ho tento tah nepotvrdil');

        return [[], fn () => $id];
    }, AcceptedTimeClaim::OTHER_APPOINTMENT],
    'domluvený podržením s povolením oblasti v témž tahu' => [function (mixed $test): array {
        GrantedAreas::install(true, onlyFor: $test->scene->customerId);

        return [
            [HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $test->scene->jobId))],
            fn () => tap(HoldTurns::appointments($test->scene)[0], fn ($held) => expect($held->state)->toBe(AppointmentState::Agreed))->id,
        ];
    }, AcceptedTimeClaim::OTHER_APPOINTMENT],
    'zákazník termín zrušil mezi potvrzením a odpovědí' => [function (mixed $test): array {
        $id = offeredByTradesman($test->scene);

        return [
            [Reply::withToolCall(ConfirmOfferedTimeTool::NAME, ['starts_at' => OFFERED_AT], id: 'call_accept')],
            fn () => tap($id, fn () => Appointments::ok($test->scene->cancel($test->scene->customer(), $id))),
        ];
    }, AcceptedTimeClaim::NOT_AGREED],
]);

it('druhé volání v témž tahu: Bára se dozví, že termín už potvrdila, a čas řekne tvrzením accepted_time', function () {
    $id = offeredByTradesman($this->scene);
    FakeModel::swap([
        Reply::withToolCall(ConfirmOfferedTimeTool::NAME, ['starts_at' => OFFERED_AT], id: 'call_accept'),
        Reply::withToolCall(ConfirmOfferedTimeTool::NAME, ['starts_at' => OFFERED_AT], id: 'call_again'),
        Reply::withText('Hotovo.'),
        ReplyTurns::forcedFails(),
    ]);

    Turns::run($this->scene->company, $this->room);
    HoldTurns::consumers();

    expect(RecordingDecision::output('call_again')->text)->toBe(sprintf(ConfirmOfferedTimeTool::AGREED_IN_TURN, $id))
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and(acceptedNotices($this))->toHaveCount(1);
});

it('dvě nabídky téhož zákazníka se stejným začátkem: Bára nehádá a nic se nepotvrdí', function () {
    $first = offeredByTradesman($this->scene);
    $second = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 11:00'));
    Appointments::ok($this->scene->propose($this->scene->tradesman(), $second, Appointments::slot('2026-11-12 09:00')));

    $result = acceptedInTurn($this);

    expect($result->text)->toBe(ConfirmOfferedTimeTool::NOT_OFFERED)
        ->and([$this->scene->load($first)->state, $this->scene->load($second)->state])->toBe([AppointmentState::AwaitingCustomer, AppointmentState::AwaitingCustomer])
        ->and(acceptedNotices($this))->toBe([]);
});

it('druhé „ano“ po domluvě: Bára se dozví, že je domluveno, nic dalšího nepotvrdí a řemeslník druhou zprávu nedostane', function () {
    $id = offeredByTradesman($this->scene);
    acceptedInTurn($this);
    Rooms::sms($this->scene->company, '777123456', 'Ano, díky, platí.');
    RecordingDecision::forget();

    $result = acceptedInTurn($this);

    expect($result->text)->toBe(sprintf(ConfirmOfferedTimeTool::ALREADY_AGREED, $id))
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and(acceptedNotices($this))->toHaveCount(1);
});

it('nabídku na zakázce, která čeká na kontrolu řemeslníka, Bára nenajde (#738)', function () {
    $id = offeredByTradesman($this->scene);
    Proposals::send($this->scene->company, new RaiseProposal('notice', 'room', $this->room, ['text' => 'Zakázka ke kontrole.'], JobsUnderReview::key($this->scene->jobId)));

    $result = acceptedInTurn($this);

    expect($result->text)->toBe(ConfirmOfferedTimeTool::NOT_OFFERED)
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer);
});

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

it('čas nabídky, který si mezitím jiný zákazník podržel odkazem, Bára nepotvrdí a tah pošle na ask_tradesman (#352, D4, místo 3)', function () {
    $id = offeredByTradesman($this->scene);
    $other = $this->scene->otherCustomer();
    $held = $other->held($other->customer(), Appointments::slot('2026-11-12 09:30'));

    $result = acceptedInTurn($this);

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toContain('srážku rozhodne řemeslník')
        ->and($result->text)->toContain('zeptej se řemeslníka přes ask_tradesman')
        ->and([$this->scene->load($id)->state, $this->scene->load($held)->state])->toBe([AppointmentState::AwaitingCustomer, AppointmentState::AwaitingTradesman])
        ->and(acceptedNotices($this))->toBe([]);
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
    FakeModel::swap([Reply::withToolCall(ConfirmOfferedTimeTool::NAME, ['starts_at' => OFFERED_AT], id: 'call_accept'), Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);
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
