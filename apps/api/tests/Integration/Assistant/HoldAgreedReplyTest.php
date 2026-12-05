<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Assistant\Tools\ConfirmOfferedTime\ConfirmOfferedTimeTool;
use App\Domain\Assistant\Tools\HoldAppointment\HoldAppointmentTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\AcceptedTime\AcceptedTimeClaim;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\StepKind;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Zákazník uslyší rovnou domluvený termín bez karty (#1790). Zakladatel 5. 12. 2026, doslova: „bara ma podrzet termin
 * a potvrdit sama a remeslnik az pozdeji to kdyztak zrusit snad ne v aplikaci“. S povolením oblasti termínů podrží Bára
 * čas rovnou jako domluvený; tvrzení `accepted_time` má oporu v termínu, jehož domluvu (`appointment.agreed`) způsobil
 * příkaz volání `hold_appointment` téhož tahu, ne v textu. Povolení dává falešné `GrantedAreas` (zapnutí výchozího
 * stavu je #1791); bez něj se termín nedomluví, jako dnes. Šev 3: tah s fake modelem nad skutečným režimem zákazník.
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | podržení → `agreed`, odpověď s `accepted_time` | odpověď odejde, žádná karta, řemeslník jedno oznámení z podržení |
 * | `accepted_time` na termín z jiného tahu | rada OTHER_APPOINTMENT, jako dnes |
 * | podržení čeká (srážka, bez povolení) | `accepted_time` bez opory, rada NOT_AGREED, Bára řekne, že ověří |
 * | krok deníku | `appointment_agreed` s časem termínu; u čekajícího žádný |
 */

uses(CleanDatabase::class);

const HOLD_AGREED_REPLY = 'Hotovo, máte to domluvené {claim:1}.';

const HOLD_AGREED_SENT = 'Hotovo, máte to domluvené ve středu 11. listopadu v 9:00.';

const HOLD_AGREED_VERIFY = 'Středu v 9:00 jsem vám podržela a ověřím ji u řemeslníka.';

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    $this->room = HoldTurns::room($this->scene);
});

afterEach(fn () => HoldTurns::repair());

/** Odpověď s `accepted_time` na termín z výsledku podržení v tahu (id má model z výsledku nástroje). */
function holdAgreedReply(string $id = 'call_reply'): Closure
{
    return fn () => ReplyTurns::call(HOLD_AGREED_REPLY, [['kind' => 'accepted_time', 'appointment_id' => HoldTurns::facts(RecordingDecision::output('call_hold'))['appointment_id']]], $id);
}

/** @return list<array<string, mixed>> výsledky kroků „udělal“ firmy scény */
function holdAgreedSteps(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => AssistantStep::query()->where('kind', StepKind::Did)->orderBy('created_at')->get()->map(fn (AssistantStep $step) => $step->result)->all());
}

it('podržení s povolením je domluvené a zákazník to uslyší hned: odpověď bez karty, řemeslník jedno oznámení, krok v deníku s časem', function () {
    GrantedAreas::install(true, onlyFor: $this->scene->customerId, onlyType: HoldAppointment::class);
    $model = FakeModel::swap([HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $this->scene->jobId)), holdAgreedReply(), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($this->scene->company, $this->room);

    expect(HoldTurns::appointments($this->scene)[0]->state)->toBe(AppointmentState::Agreed)
        ->and(RecordingDecision::output('call_hold')->text)->toContain('tvrzením accepted_time')
        ->and(Turns::steps($this->scene->company))->toContain('gate_decision:execute_and_notify', 'gate_decision:execute')->not->toContain('gate_decision:propose')
        ->and($model->remaining())->toBe(1)
        ->and(array_column(Turns::outbound($this->scene->company, $this->room), 'body'))->toBe([HOLD_AGREED_SENT])
        ->and(HoldTurns::otherProposals($this->scene))->toBe([['notice', 'Domluvila jsem termín středa 11. 11. v 9:00. Oblast termínů je povolená; když se ti nehodí, zruš ho.']])
        // Výsledek kroku je jsonb: pořadí klíčů neplatí.
        ->and(holdAgreedSteps($this->scene))->toEqual([[
            'change' => 'appointment_agreed',
            'period' => ['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00'],
        ]]);
});

it('accepted_time na domluvený termín z jiného tahu oporu nemá ani s povolením: rada jako dnes, nic neodejde s ním', function () {
    GrantedAreas::install(true, onlyFor: $this->scene->customerId, onlyType: HoldAppointment::class);
    $earlier = $this->scene->agreed(Appointments::slot('2026-11-12 09:00'));
    BlindFake::knows($earlier, 'termín domluvený v dřívějším tahu; v rozhovoru ho Bára má z výsledku get_job_details');
    $model = FakeModel::swap([
        ReplyTurns::call(HOLD_AGREED_REPLY, [['kind' => 'accepted_time', 'appointment_id' => $earlier]]),
        ReplyTurns::call('Na který termín se ptáte?', [], 'call_second'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($this->scene->company, $this->room);

    expect(ReplyTurns::results($model)[0][0])->toContain(AcceptedTimeClaim::OTHER_APPOINTMENT)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(array_column(Turns::outbound($this->scene->company, $this->room), 'body'))->toBe(['Na který termín se ptáte?'])
        ->and(holdAgreedSteps($this->scene))->toBe([]);
});

it('podržení, které čeká na řemeslníka, accepted_time nepodepře: Bára dostane radu a řekne, že ověří; krok domluvy nevznikne', function (Closure $setup) {
    $setup($this->scene);
    $model = FakeModel::swap([
        HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $this->scene->jobId)),
        holdAgreedReply('call_first'),
        ReplyTurns::call(HOLD_AGREED_VERIFY, [], 'call_second'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($this->scene->company, $this->room);
    $held = array_values(array_filter(HoldTurns::appointments($this->scene), fn ($appointment) => $appointment->job_id === $this->scene->jobId));

    expect($held[0]->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(ReplyTurns::results($model)[1][0])->toContain(AcceptedTimeClaim::NOT_AGREED)
        ->and(ReplyTurns::results($model)[1][1])->toBeTrue()
        ->and(array_column(Turns::outbound($this->scene->company, $this->room), 'body'))->toBe([HOLD_AGREED_VERIFY])
        ->and(holdAgreedSteps($this->scene))->toBe([]);
})->with([
    'bez povolení (produkční stav)' => [fn () => GrantedAreas::install(false)],
    'srážka s jiným čekajícím termínem, s povolením' => [function (Appointments $scene) {
        $other = $scene->otherCustomer();
        $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));
        GrantedAreas::install(true, onlyFor: $scene->customerId, onlyType: HoldAppointment::class);
    }],
]);

// Review #1799 (mutace F4): oporu dá jen volání, jehož výsledek nástroje uspěl. Když příkaz domluvu způsobil, ale krok
// výsledku je chyba, `accepted_time` termín nepodepře; pravidlo je sdílené pro `hold_appointment` i `confirm_offered_time`.
it('domluva z volání, jehož výsledek nástroje skončil chybou, accepted_time nepodepře', function (Closure $setup, string $tool) {
    [$call, $id] = $setup($this->scene);
    $model = FakeModel::swap([
        $call,
        function () use ($tool, $id) {
            DB::connection(Connections::OWNER)->table('assistant_turn_steps')->where('kind', 'tool_result')->where('tool_name', $tool)->update(['is_error' => true]);

            return ReplyTurns::call(HOLD_AGREED_REPLY, [['kind' => 'accepted_time', 'appointment_id' => $id()]], 'call_first');
        },
        ReplyTurns::call(HOLD_AGREED_VERIFY, [], 'call_second'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($this->scene->company, $this->room);

    expect(ReplyTurns::results($model)[1][0])->toContain(AcceptedTimeClaim::OTHER_APPOINTMENT)
        ->and(ReplyTurns::results($model)[1][1])->toBeTrue()
        ->and(array_column(Turns::outbound($this->scene->company, $this->room), 'body'))->toBe([HOLD_AGREED_VERIFY]);
})->with([
    'hold_appointment s povolením' => [function (Appointments $scene): array {
        GrantedAreas::install(true, onlyFor: $scene->customerId, onlyType: HoldAppointment::class);

        return [HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId)), fn () => HoldTurns::facts(RecordingDecision::output('call_hold'))['appointment_id']];
    }, HoldAppointmentTool::NAME],
    'confirm_offered_time' => [function (Appointments $scene): array {
        GrantedAreas::install(false);
        $id = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
        Appointments::ok($scene->propose($scene->tradesman(), $id, Appointments::slot('2026-11-12 09:00')));
        HoldTurns::consumers();
        BlindFake::knows($id, 'termín nabídnutý řemeslníkem v přípravě testu; v rozhovoru ho Bára má z výsledku confirm_offered_time');

        return [Reply::withToolCall(ConfirmOfferedTimeTool::NAME, ['starts_at' => '2026-11-12T09:00:00+01:00'], id: 'call_accept'), fn () => $id];
    }, ConfirmOfferedTimeTool::NAME],
]);

// Review #1799 (mutace F3): rovnou domluvený termín v tahu nepodepře termín jiného zákazníka.
it('accepted_time na termín jiného zákazníka v tahu, který termín rovnou domluvil: nemá oporu a neodejde', function () {
    GrantedAreas::install(true, onlyFor: $this->scene->customerId, onlyType: HoldAppointment::class);
    $foreign = $this->scene->otherCustomer()->agreed(Appointments::slot('2026-11-12 09:00'));
    BlindFake::knows($foreign, 'termín jiného zákazníka z přípravy testu; test hlídá, že ho tvrzení nepodepře');
    $model = FakeModel::swap([
        HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $this->scene->jobId)),
        ReplyTurns::call(HOLD_AGREED_REPLY, [['kind' => 'accepted_time', 'appointment_id' => $foreign]], 'call_first'),
        ReplyTurns::call(HOLD_AGREED_VERIFY, [], 'call_second'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($this->scene->company, $this->room);

    $held = array_values(array_filter(HoldTurns::appointments($this->scene), fn ($appointment) => $appointment->job_id === $this->scene->jobId));

    expect($held[0]->state)->toBe(AppointmentState::Agreed)
        ->and(ReplyTurns::results($model)[1][1])->toBeTrue()
        ->and(ReplyTurns::results($model)[1][0])->toContain('nic neodešlo')
        ->and(array_column(Turns::outbound($this->scene->company, $this->room), 'body'))->toBe([HOLD_AGREED_VERIFY]);
});
