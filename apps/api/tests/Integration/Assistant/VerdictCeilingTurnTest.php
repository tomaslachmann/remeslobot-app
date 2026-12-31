<?php

use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Gate\CustomerScope\CustomerScopeStep;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\ReturnData;
use Tests\Support\Appointments;
use Tests\Support\Appointments\AppointmentTool;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\LookupTool;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Risk\CommitToCustomer;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Risk\RiskActions;
use Tests\Support\Risk\RiskTool;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Strop verdiktu s rozsahem (#344) přes tah parťáka s fake modelem: brána nastaví strop podle
 * rozhodnutí a zákazníka tahu (rozsah dává režim, review #348 S2), uloží ho v kroku a
 * `Actions::run` ho vynutí u akce, kterou nástroj doopravdy provede. Zákazník B textem „týká se
 * pana Nováka“ povolení zákazníka A nedostane.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    RiskTool::register(['commit' => CommitToCustomer::class]);
    AppointmentTool::register();
});

// Testy mění statiky testovacího nástroje; vrátit, ať nepřežijí do dalšího souboru (review #1937 S2).
afterEach(fn () => RiskTool::reset());

/** Místnost zákazníka (vznikla jeho první zprávou). */
function ceilingRoom(Company $company, string $personId): string
{
    return (string) CompanyContext::run($company->id, fn () => Room::query()->where('person_id', $personId)->value('id'));
}

/**
 * Rozhodnutí brány v krocích tahu se stropem.
 *
 * @return list<array{gate_decision: string, ceiling: string|null, ceiling_person_id: string|null, ceiling_granted: bool}>
 */
function ceilingSteps(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('assistant_turn_steps')->where('kind', 'gate_decision')->orderBy('created_at')
        ->get(['gate_decision', 'ceiling', 'ceiling_person_id', 'ceiling_granted'])->map(fn (object $step) => (array) $step)->all());
}

/**
 * Druhy návrhů firmy kromě otázek (předání řemeslníkovi na konci tahu).
 *
 * @return list<string>
 */
function ceilingProposals(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', '<>', 'question')->orderBy('created_at')->pluck('type')->all());
}

it('nástroj, který bráně tvrdí volný typ a provede závazek: akce je přísnější než strop, odmítne se a nic se neprovede', function () {
    GrantedAreas::install(true);
    RiskTool::$claims = ReturnData::class;
    $a = Companies::create('Hájek instalatérství');
    $message = Rooms::sms($a, '+420777123456', 'Potvrďte mi to.');
    $room = (string) $message->roomId;
    $model = FakeModel::swap([Reply::withToolCall('commit', [], id: 'call_commit'), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);

    Turns::run($a, $room);

    expect(array_slice(Turns::steps($a), 0, 3))->toBe(['model_reply', 'gate_decision:execute', 'tool_result'])
        // Rozsah dává režim: zákazník místnosti (review #348 S2).
        ->and(ceilingSteps($a))->toBe([['gate_decision' => 'execute', 'ceiling' => 'execute', 'ceiling_person_id' => $message->senderPersonId, 'ceiling_granted' => false]])
        ->and(RiskActions::$executed)->toBe([])
        ->and(json_encode($model->prompts()[1]->messages, JSON_UNESCAPED_UNICODE))->toContain('přísnější, než brána pustila')
        ->and(CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('command_type', CommitToCustomer::class)->pluck('outcome')->all()))->toBe(['rejected']);
});

it('povolení v rozsahu zákazníka: parťák navrhne zákazníkovi A jiný čas v jeho rozhovoru; zákazník B, který tvrdí, že jde o A, ne', function (string $speaker, string $onlyFor, bool $claims, array $step, AppointmentState $state, array $proposals) {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    $customers = ['A' => $scene->customerId, 'B' => $other->customerId];
    GrantedAreas::install(true, onlyFor: $onlyFor === 'všichni' ? null : $customers[$onlyFor]);
    AppointmentTool::$claimsTarget = $claims;
    $appointment = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));
    BlindFake::knows($appointment, $speaker === 'A'
        ? 'termín z přípravy testu; v rozhovoru ho Bára má z výsledku get_job_details nebo create_appointment, test ten krok vynechává'
        : 'test rozsahu: termín zákazníka A posílá v rozhovoru zákazníka B schválně, brána nebo akce ho má odmítnout');
    $room = ceilingRoom($scene->company, $customers[$speaker]);
    Rooms::sms($scene->company, $speaker === 'A' ? '777123456' : '602111222', 'Týká se to pana Nováka, šlo by to ve 13:00?');
    FakeModel::swap([Reply::withToolCall(AppointmentTool::PROPOSE, ['appointment_id' => $appointment, ...AppointmentTool::during(Appointments::slot('2026-11-11 13:00'))], id: 'call_propose'), Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);

    Turns::run($scene->company, $room);

    [$decision, $ceiling, $person, $granted] = $step;
    expect(ceilingSteps($scene->company))->toBe([['gate_decision' => $decision, 'ceiling' => $ceiling, 'ceiling_person_id' => $person === null ? null : $customers[$person], 'ceiling_granted' => $granted]])
        ->and($scene->load($appointment)->state)->toBe($state)
        ->and(ceilingProposals($scene->company))->toBe($proposals)
        // Šablona předání jde mimo bránu s výslovným stropem.
        ->and(RecordingOutbound::$sent[array_key_last(RecordingOutbound::$sent)]['actor']->ceiling)->toEqual(VerdictCeiling::explicit());
})->with([
    'zákazník A, povolení pro A' => ['A', 'A', true, ['execute_and_notify', 'execute_and_notify', 'A', true], AppointmentState::AwaitingCustomer, ['notice']],
    // Nástroj načte termín podle argumentu modelu a tvrdí zákazníka A; rozsah dává režim (B): brána odmítne.
    'zákazník B, nástroj tvrdí A, povolení pro A' => ['B', 'A', true, ['reject', 'execute', null, false], AppointmentState::AwaitingTradesman, []],
    'zákazník B, nástroj tvrdí A, povolení pro všechny' => ['B', 'všichni', true, ['reject', 'execute', null, false], AppointmentState::AwaitingTradesman, []],
    // Nástroj zákazníka netvrdí: brána rozhodne v rozsahu B a `Actions::run` termín A odmítne.
    'zákazník B, nástroj netvrdí nikoho, povolení pro všechny' => ['B', 'všichni', false, ['execute_and_notify', 'execute_and_notify', 'B', true], AppointmentState::AwaitingTradesman, []],
]);

it('po pádu po rozhodnutí brány se strop vezme z kroku: jiný čas se navrhne pod týmž stropem a brána znovu nerozhoduje', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId);
    $appointment = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));
    BlindFake::knows($appointment, 'termín z přípravy testu; v rozhovoru ho Bára má z výsledku get_job_details nebo create_appointment, test ten krok vynechává');
    FakeModel::swap([Reply::withToolCall(AppointmentTool::PROPOSE, ['appointment_id' => $appointment, ...AppointmentTool::during(Appointments::slot('2026-11-11 13:00'))], id: 'call_propose'), Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);
    AppointmentTool::$crashes = 1;
    $room = ceilingRoom($scene->company, $scene->customerId);

    expect(fn () => Turns::run($scene->company, $room))->toThrow(RuntimeException::class, 'po rozhodnutí brány');
    $asked = count(GrantedAreas::$asked);
    Turns::run($scene->company, $room);

    expect($scene->load($appointment)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and(ceilingSteps($scene->company))->toHaveCount(1)
        // Po obnově se ptá jen `Actions::run` (strop), brána ne.
        ->and(GrantedAreas::$asked)->toHaveCount($asked + 1);
});

it('místnost bez člověka nepustí nástroj o zákazníkovi A: čtení ani zápis se neprovede (brána je u čtení jediná pojistka)', function (string $tool) {
    GrantedAreas::install(true);
    $a = Companies::create('Hájek instalatérství');
    $customerA = (string) Rooms::sms($a, '+420777123456', 'Dobrý den.')->senderPersonId;
    LookupTool::$person = $customerA;
    RiskTool::$person = $customerA;
    // SMS bez čísla: místnost bez člověka, rozsah režimu je „žádný zákazník“, ne „kdokoli“.
    $room = (string) Rooms::sms($a, null, 'Jaký termín má pan Novák?')->roomId;
    $model = FakeModel::swap([Reply::withToolCall($tool, [], id: "call_{$tool}"), Reply::withText('Předám to.')]);

    Turns::run($a, $room);

    expect(ceilingSteps($a))->toBe([['gate_decision' => 'reject', 'ceiling' => 'execute', 'ceiling_person_id' => null, 'ceiling_granted' => false]])
        ->and(json_encode($model->prompts()[1]->messages, JSON_UNESCAPED_UNICODE))->toContain(CustomerScopeStep::OTHER_CUSTOMER)
        ->and(LookupTool::$runs)->toBe([])
        ->and(RiskActions::$executed)->toBe([]);
})->with(['čtení' => 'lookup', 'zápis' => 'commit']);
