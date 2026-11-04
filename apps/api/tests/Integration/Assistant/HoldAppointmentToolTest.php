<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolResult;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Gate\CustomerScope\CustomerScopeStep;
use App\Domain\Assistant\Tools\HoldAppointment\HoldAppointmentTool;
use App\Domain\Assistant\Tools\HoldAppointment\HoldScene;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Turns;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Nástroj podržení termínu `hold_appointment` v rozhovoru se zákazníkem (#345, rozhodnutí manažera
 * G1, G2 a G5). Bez povolení oblasti se čas podrží hned jako termín čekající na řemeslníka a ten
 * dostane jedinou otázku; s povolením je termín rovnou domluvený a řemeslník dostane zprávu složenou
 * ze stavu termínu. Nepatří-li žádost k otevřené zakázce, vznikne poptávka zákazníka tahu.
 * „Teď“ je pondělí 9. 11. 2026 10:00, lhůta na potvrzení úterý 10. 11. 12:00.
 */

uses(CistaDatabaze::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

afterEach(fn () => Turns::repairInserts());

/** Vstup nástroje: zaměření v čase `$slot` k zakázce `$jobId` (`null` = nová poptávka `$title`). */
function holdInput(TimeRange $slot, ?string $jobId, ?string $title = null, string $kind = 'survey'): array
{
    return ['kind' => $kind, 'parts' => [['starts_at' => $slot->start->toIso8601String(), 'ends_at' => $slot->end->toIso8601String()]], 'job_id' => $jobId, 'title' => $title];
}

/** Místnost zákazníka scény. */
function holdRoom(Appointments $scene): string
{
    return (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $scene->customerId)->value('id'));
}

/** Tah zákazníka, ve kterém model zavolá `hold_appointment` se vstupem `$input`; vrátí výsledek volání. */
function holdTurn(Appointments $scene, array $input): ToolResult
{
    $model = FakeModel::swap([Reply::withToolCall(HoldAppointmentTool::NAME, $input, id: 'call_hold'), Reply::withText('Hotovo.')]);
    Turns::run($scene->company, holdRoom($scene));

    return $model->prompts()[1]->messages[2]->content[0];
}

/** Fakta z výsledku pro model (druhý řádek, JSON). @return array<string, mixed> */
function holdFacts(ToolResult $result): array
{
    $lines = explode("\n", $result->content);

    return json_decode((string) end($lines), true, flags: JSON_THROW_ON_ERROR);
}

/** Volné časy z faktů jako lokální začátky. @return list<string> */
function holdFreeSlots(ToolResult $result): array
{
    return array_map(fn (array $slot) => CarbonImmutable::parse($slot['starts_at'])->setTimezone(Appointments::TIMEZONE)->format('Y-m-d H:i'), holdFacts($result)['free_slots'] ?? []);
}

/** Termíny firmy scény od nejstaršího. @return list<Appointment> */
function holdAppointments(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => array_values(Appointment::query()->orderBy('created_at')->get()->all()));
}

/** Všechny otázky firmy: druh obsahu. @return list<string> */
function holdQuestions(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'question')->orderBy('created_at')->get()
        ->map(fn (Proposal $proposal) => $proposal->payload['kind'])->all());
}

/** Návrhy firmy kromě otázek: druh a text zprávy. @return list<array{string, mixed}> */
function holdOtherProposals(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', '<>', 'question')->orderBy('created_at')->get()
        ->map(fn (Proposal $proposal) => [$proposal->type, $proposal->payload['text'] ?? null])->all());
}

function holdConsumers(): void
{
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();
}

it('bez povolení oblasti se čas podrží hned, čeká na řemeslníka do lhůty a řemeslník dostane jedinou otázku', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);

    $result = holdTurn($scene, holdInput(Appointments::slot('2026-11-11 09:00'), $scene->jobId));
    holdConsumers();
    [$appointment] = holdAppointments($scene);

    // G1: žádný návrh „smím podržet?“; jedna otázka potvrdit / jiný čas / odmítnout, předání nahrazuje.
    expect(Turns::steps($scene->company))->toContain('gate_decision:execute')
        ->and($appointment->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($appointment->hold_expires_at?->eq(Appointments::at('2026-11-10 12:00')))->toBeTrue()
        ->and(array_column($scene->events(), 'type'))->toBe(['appointment.requested'])
        ->and(holdQuestions($scene))->toBe(['appointment_request'])
        ->and(holdOtherProposals($scene))->toBe([])
        ->and(Turns::handoffs($scene->company))->toBe([])
        ->and($result->isError)->toBeFalse()
        ->and($result->content)->toStartWith('Termín je podržený a čeká na potvrzení řemeslníka do hold_expires_at.')
        ->and(holdFacts($result))->toMatchArray(['appointment_id' => $appointment->id, 'state' => 'awaiting_tradesman', 'new_enquiry_job_id' => null])
        // TODO(#214): zákazník zatím dostane šablonu předání; termín mu řekne `reply_customer`.
        ->and(Turns::outbound($scene->company, holdRoom($scene)))->toHaveCount(1);
});

it('řemeslník odpoví na otázku k podržení: potvrdit termín domluví, odmítnout ho uvolní', function (string $option, AppointmentState $state) {
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    holdTurn($scene, holdInput(Appointments::slot('2026-11-11 09:00'), $scene->jobId));
    $question = CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'question')->sole());

    Proposals::answer($scene->company, $scene->workerId, $question->id, ['option' => $option]);
    holdConsumers();

    expect(holdAppointments($scene)[0]->state)->toBe($state);
})->with([
    'potvrdit' => ['confirm', AppointmentState::Agreed],
    'odmítnout' => ['decline', AppointmentState::Released],
]);

it('otázka k podržení se stáhne, když řemeslník termín vyřídí jinde (potvrdí ho v aplikaci)', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    holdTurn($scene, holdInput(Appointments::slot('2026-11-11 09:00'), $scene->jobId));

    Appointments::ok($scene->confirm($scene->tradesman(), holdAppointments($scene)[0]->id));
    holdConsumers();

    expect(CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'question')->sole()->status->value))->toBe('withdrawn');
});

it('s povolením oblasti je termín rovnou domluvený a zpráva řemeslníkovi to řekne podle stavu', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId);

    $result = holdTurn($scene, holdInput(Appointments::slot('2026-11-11 09:00'), $scene->jobId));

    expect(Turns::steps($scene->company))->toContain('gate_decision:execute_and_notify')
        ->and(holdAppointments($scene)[0]->state)->toBe(AppointmentState::Agreed)
        ->and(array_column($scene->events(), 'type'))->toBe(['appointment.requested', 'appointment.agreed'])
        ->and(holdOtherProposals($scene))->toBe([['notice', 'Domluvil jsem termín středa 11. 11. v 9:00. Oblast termínů je povolená; když se ti nehodí, zruš ho.']])
        ->and(holdQuestions($scene))->not->toContain('appointment_request')
        ->and($result->content)->toStartWith('Termín je domluvený a řemeslník dostal zprávu.');
});

it('s povolením, ale přes jiné čekající podržení termín čeká: zpráva neřekne „domluvil“, model dostane volné časy', function () {
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));
    GrantedAreas::install(true, onlyFor: $scene->customerId);

    $result = holdTurn($scene, holdInput(Appointments::slot('2026-11-11 09:00'), $scene->jobId));

    expect(holdAppointments($scene)[1]->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(holdOtherProposals($scene))->toBe([['notice', 'Podržel jsem termín středa 11. 11. v 9:00, čeká na tvoje potvrzení. Kryje se s jiným čekajícím termínem, srážku rozhodneš v otázce ke srážce.']])
        ->and(holdQuestions($scene))->not->toContain('appointment_request')
        ->and($result->content)->toContain('Kryje se s jiným čekajícím termínem a srážku rozhodne řemeslník.')
        ->and(holdFreeSlots($result))->toBe(['2026-11-10 12:00', '2026-11-11 08:00']);
});

it('čas před lhůtou se nepodrží a model dostane volné časy až po lhůtě', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);

    $result = holdTurn($scene, holdInput(Appointments::slot('2026-11-10 09:00'), $scene->jobId));

    expect(holdAppointments($scene))->toBe([])
        ->and($result->isError)->toBeTrue()
        ->and($result->content)->toStartWith('Termín se nepodržel: Takový čas se nenabízí')
        ->and(holdFreeSlots($result))->toBe(['2026-11-10 12:00', '2026-11-11 08:00']);
});

it('žádost bez otevřené zakázky založí poptávku zákazníka tahu s názvem z argumentu a termín k ní', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);

    $result = holdTurn($scene, holdInput(Appointments::slot('2026-11-11 09:00'), null, 'Zaměření koupelny'));
    $enquiry = CompanyContext::run($scene->company->id, fn () => Job::query()->whereKeyNot($scene->jobId)->sole());

    expect([$enquiry->customer_person_id, $enquiry->title, $enquiry->status->value, $enquiry->source_channel])->toBe([$scene->customerId, 'Zaměření koupelny', 'enquiry', 'sms'])
        ->and(holdAppointments($scene)[0]->job_id)->toBe($enquiry->id)
        ->and(holdFacts($result)['new_enquiry_job_id'])->toBe($enquiry->id);
});

it('žádost k otevřené zakázce zákazníka poptávku nezaloží', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);

    holdTurn($scene, holdInput(Appointments::slot('2026-11-11 09:00'), $scene->jobId, 'Zaměření koupelny'));

    expect(CompanyContext::run($scene->company->id, fn () => Job::query()->pluck('id')->all()))->toBe([$scene->jobId])
        ->and(holdAppointments($scene)[0]->job_id)->toBe($scene->jobId);
});

it('zakázka jiného zákazníka z argumentu modelu: brána volání odmítne a nic se nepodrží', function () {
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    GrantedAreas::install(false);

    $result = holdTurn($scene, holdInput(Appointments::slot('2026-11-11 09:00'), $other->jobId));

    expect(Turns::steps($scene->company))->toContain('gate_decision:reject')
        ->and($result->content)->toBe(CustomerScopeStep::OTHER_CUSTOMER)
        ->and(holdAppointments($scene))->toBe([]);
});

it('práci bez povolení parťák nepodrží a poptávku k ní nezaloží (pevná hranice)', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);

    $result = holdTurn($scene, holdInput(Appointments::slot('2026-11-12 09:00', 120), null, 'Pokládka podlahy', 'work'));

    expect($result->content)->toBe('Termín se nepodržel: Tenhle druh termínu nabízí jen řemeslník.')
        ->and(holdAppointments($scene))->toBe([])
        ->and(CompanyContext::run($scene->company->id, fn () => Job::query()->count()))->toBe(1)
        ->and(holdQuestions($scene))->toBe(['handoff']);
});

it('ve firmě s víc členy parťák nehádá, kdo pojede: nic nepodrží a předá řemeslníkovi', function () {
    $scene = Appointments::scene();
    Firmy::clen($scene->company, Firmy::user());
    GrantedAreas::install(false);

    $result = holdTurn($scene, holdInput(Appointments::slot('2026-11-11 09:00'), $scene->jobId));

    expect($result->content)->toBe(HoldScene::NO_WORKER)
        ->and(holdAppointments($scene))->toBe([])
        ->and(holdQuestions($scene))->toBe(['handoff']);
});

it('místnost bez člověka termín nedostane: předání řemeslníkovi', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    // SMS bez čísla: místnost bez člověka.
    $room = (string) Rooms::sms($scene->company, null, 'Můžete ve středu?')->roomId;
    $model = FakeModel::swap([Reply::withToolCall(HoldAppointmentTool::NAME, holdInput(Appointments::slot('2026-11-11 09:00'), null, 'Zaměření'), id: 'call_hold'), Reply::withText('Hotovo.')]);

    Turns::run($scene->company, $room);

    expect($model->prompts()[1]->messages[2]->content[0]->content)->toBe(HoldScene::NO_CUSTOMER)
        ->and(holdAppointments($scene))->toBe([])
        ->and(holdQuestions($scene))->toBe(['handoff']);
});

it('obnovený tah po pádu před výsledkem nástroje nepodrží podruhé ani nezaloží druhou poptávku či otázku', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    $room = holdRoom($scene);
    FakeModel::swap([Reply::withToolCall(HoldAppointmentTool::NAME, holdInput(Appointments::slot('2026-11-11 09:00'), null, 'Zaměření koupelny'), id: 'call_hold'), Reply::withText('Hotovo.')]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($scene->company, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    Turns::run($scene->company, $room);

    expect(holdAppointments($scene))->toHaveCount(1)
        ->and(CompanyContext::run($scene->company->id, fn () => Job::query()->count()))->toBe(2)
        ->and(holdQuestions($scene))->toBe(['appointment_request'])
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');
});
