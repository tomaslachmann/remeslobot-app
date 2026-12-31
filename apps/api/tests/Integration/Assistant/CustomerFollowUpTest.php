<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Facts\TradesmanWords;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Gate\GateCall;
use App\Domain\Assistant\Gate\Source\SourceStep;
use App\Domain\Assistant\Internal\TurnCursor;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Skips\DailyTurnCap\DailyTurnCap;
use App\Domain\Assistant\Sources\FollowUp\FollowUpSource;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\CloseHandoff\CloseHandoffTool;
use App\Domain\Assistant\Tools\CreateAppointment\CreateAppointmentTool;
use App\Domain\Assistant\Tools\NoteFromCustomer\NoteFromCustomerTool;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Actions\AnswerInConversation;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Navazující tah po zavření předání (#731; zakladatel 8. 11. 2026: „Bára mu odpoví (Recommended)“, cena
 * a termín přes kartu, dokud není #58; sleva je cena, rozhodnutí manažera). Přes šev: tah řemeslníka
 * s `close_handoff`, konzumenti událostí, job tahu pro zákazníka s fake modelem.
 * Tah zapisuje vlastním spojením, proto čistá databáze.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->scene = Appointments::scene();
    // Konzumenti začínají od chvíle, kdy poprvé běží (StartFrom::Now): tady si založí kurzor.
    app(EventConsumers::class)->run();
});

it('navazující tah nebere, co zákazník dopíše za jeho běhu: to čeká na běžný tah (#844)', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($company, $room));
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Řemeslník vám slevu dá a pošle vám nabídku.', [['kind' => 'relayed_discount']]), ReplyTurns::checkPasses()]);
    Rooms::sms($company, '+420602111222', 'A kdy to bude?');

    $subject = app(TurnSubjects::class)->get(RoomTurnSubject::NAME);
    [$arrived, $inRoom] = CompanyContext::run($company->id, function () use ($company, $subject, $room): array {
        $turn = TurnRecord::query()->whereKey(FollowUpTurns::turns($company)[0]->id)->firstOrFail()->turn();

        return [app(TurnSources::class)->of($turn)->arrived($turn, $subject, ['sms']), $subject->inputs($room, ['sms'], $turn->lastInputId)];
    });

    // Zpráva v místnosti po vstupu tahu je, zdroj navazujícího tahu ji ale za běhu nedává.
    expect(array_map(fn (TurnInput $input) => $input->body, $inRoom->items))->toContain('A kdy to bude?')
        ->and($arrived->isEmpty())->toBeTrue();
});

it('sleva z jeho slov jde přes kartu: žádná druhá šablona předání ani nová otázka, kontrola zná jeho slova', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    $handoff = FollowUpTurns::handoff($company, $room);
    FollowUpTurns::close($this->scene, $handoff);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Řemeslník vám slevu dá a pošle vám nabídku.', [['kind' => 'relayed_discount']]), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    expect(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(FollowUpTurns::cards($company))->toHaveCount(1)
        ->and(json_decode(FollowUpTurns::cards($company)[0]->payload, true)['command']['input']['reply']['text'])->toBe('Řemeslník vám slevu dá a pošle vám nabídku.')
        ->and($model->remaining())->toBe(1)
        ->and(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0]))->toEqual([
            ['kind' => 'relayed_discount', 'rests_on' => 'tradesman_words'],
            ['kind' => 'tradesman_words', 'content' => ['said' => FollowUpTurns::DISCOUNT, 'message' => FollowUpTurns::DISCOUNT, 'answered' => CompanyContext::run($company->id, fn () => TradesmanWords::answered(Proposals::load($company, $handoff), $company->timezone)), 'discount_claimed' => true]],
            FollowUpTurns::RECIPIENT,
        ]);
});

it('sleva z jeho slov jde přes kartu i se vším povoleným: tah zákazníka ji neodmítne a zákazník slevu neuslyší (#1612)', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($company, $room));
    GrantedAreas::install(true);

    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Řemeslník vám slevu dá.', [['kind' => 'relayed_discount']]), ReplyTurns::checkPasses()]);

    expect(Turns::steps($company))->toContain('gate_decision:propose')
        ->and(Turns::steps($company))->not->toContain('gate_decision:execute_and_notify')
        ->and(Turns::steps($company))->not->toContain('gate_decision:reject')
        ->and(FollowUpTurns::cards($company))->toHaveCount(1)
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('po schválení karty dostane zákazník přesně text, který řemeslník viděl', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($company, $room));
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Řemeslník vám slevu dá.', [['kind' => 'relayed_discount']]), ReplyTurns::checkPasses()]);

    Proposals::answer($company, Proposals::tradesman($company), FollowUpTurns::cards($company)[0]->id, ['decision' => 'approve']);
    app(EventConsumers::class)->run();

    expect(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT, 'Řemeslník vám slevu dá.']);
});

it('co cenu, termín ani slevu neříká, odejde samo a řemeslník žádnou kartu nedostane', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($company, $room), FollowUpTurns::PLAIN);

    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Řemeslník si to projde a ozve se vám.'), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT, 'Řemeslník si to projde a ozve se vám.'])
        ->and(FollowUpTurns::cards($company))->toBe([]);
});

it('tvrzení o jeho slovech v běžném tahu nemá oporu, i když ho model pošle', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    $model = FakeModel::swap([ReplyTurns::call('Slevu dostanete.', [['kind' => 'relayed_terms']]), ReplyTurns::call('Zeptám se řemeslníka.'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(FollowUpTurns::cards($company))->toBe([])
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0]))->toBe([]);
});

it('vstupem jsou jen jeho slova, v historii je, co zákazník dostal, a vyřízená zpráva znovu nepřijde', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($company, $room), FollowUpTurns::PLAIN);

    $prompt = FollowUpTurns::turnPrompt(FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Řemeslník se ozve.'), ReplyTurns::checkPasses()]));

    expect(Turns::inputsOf($prompt))->toContain(FollowUpTurns::PLAIN)->toContain('"from":"tradesman_answer"')->not->toContain(FollowUpTurns::ASKED)
        ->and($prompt->system)->toContain(FollowUpTurns::ASKED)->toContain(ReplyTurns::HANDOFF_TEXT);
});

it('jeden tah: zopakovaný job druhý nezaloží a kurzor zůstane, nová zpráva zákazníka jde běžnou cestou', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($company, $room), FollowUpTurns::PLAIN);
    $job = FollowUpTurns::job();
    FollowUpTurns::run($job, [ReplyTurns::call('Řemeslník se ozve.'), ReplyTurns::checkPasses()]);

    FollowUpTurns::run($job, []);
    Rooms::sms($company, '+420602111222', 'A kdy to bude?');
    $model = FakeModel::swap([ReplyTurns::call('Ozve se vám.'), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);

    expect(FollowUpTurns::turns($company))->toHaveCount(1)
        ->and(Turns::inputsOf(FollowUpTurns::turnPrompt($model)))->toContain('A kdy to bude?')->not->toContain(FollowUpTurns::ASKED);
});

it('v navazujícím tahu brána nic neudělá znovu: podržení ani poptávka nevzniknou', function (string $tool, array $input) {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($company, $room), FollowUpTurns::PLAIN);
    $before = DB::connection('pgsql_owner')->table('appointments')->count();

    $model = FollowUpTurns::run(FollowUpTurns::job(), [Reply::withToolCall($tool, $input, id: 'call_again'), ReplyTurns::call('Řemeslník se ozve.'), ReplyTurns::checkPasses()]);

    expect(ReplyTurns::results($model)[0][0])->toContain(FollowUpSource::NOT_HERE)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(DB::connection('pgsql_owner')->table('appointments')->count())->toBe($before)
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT, 'Řemeslník se ozve.']);
})->with([
    'podržení' => [CreateAppointmentTool::NAME, ['kind' => 'survey', 'parts' => [['starts_at' => '2026-11-12T14:00:00+01:00', 'ends_at' => '2026-11-12T15:00:00+01:00']], 'job_id' => null, 'title' => 'Sleva']],
    'poptávka' => [OpenEnquiryTool::NAME, ['title' => 'Sleva', 'separate_job' => false]],
    'poznámka' => [NoteFromCustomerTool::NAME, ['text' => 'Zvonit dvakrát.', 'about_money' => false]],
]);

it('navazující tah bez vazby na návrh akci nepustí: rozhoduje podnět tahu', function () {
    $turn = new AssistantTurn((string) Str::uuid7(), $this->scene->company->id, AssistantMode::Customer, 'room', (string) Str::uuid7(), null, (string) Str::uuid7(), 'v', CarbonImmutable::now(), TurnFollowUps::TRIGGER);
    $tool = app(CreateAppointmentTool::class);

    $verdict = app(SourceStep::class)->decide(new GateCall(new ToolCall('call', $tool->name(), '{}'), $turn, app(TurnModes::class)->of(AssistantMode::Customer), $tool));

    expect($verdict->reason)->toBe(FollowUpSource::NOT_HERE);
});

it('v navazujícím tahu se smí zeptat řemeslníka, otázka bránou projde', function () {
    $company = $this->scene->company;
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($company, FollowUpTurns::room($company)), FollowUpTurns::PLAIN);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Mám mu napsat i cenu?'], id: 'call_ask'), Reply::withText('Zeptala jsem se.')]);

    expect(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(ReplyTurns::results($model)[0][0])->not->toContain(FollowUpSource::NOT_HERE);
});

it('kontrola neprojde ani podruhé: druhá šablona nepřijde a odpověď čeká na kartě místo nového předání (#2380)', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($company, $room), FollowUpTurns::PLAIN);

    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Přijede v úterý.'), ReplyTurns::checkFinds('v úterý'), ReplyTurns::call('Přijede v úterý.'), ReplyTurns::checkFinds('v úterý')]);

    expect(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(FollowUpTurns::cards($company))->toHaveCount(1);
});

it('když tah selže, zákazník druhou šablonu nedostane a řemeslník ví, že se k němu nic nedostalo', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($company, $room));

    $model = FollowUpTurns::run(FollowUpTurns::job(), [Reply::withText('Nevím, jak to říct.')]);

    // Navazující tah vynucené volání nedělá (#1070): schéma odpovědi neumí `skip_customer_reply`.
    expect($model->prompts())->toHaveCount(1)
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toHaveCount(2)
        ->and(Turns::handoffs($company)[1]['payload']['customer_notified'])->toBeFalse();
});

it('„mluvím jen já“: tah se nespustí a Bára se dozví, co má řemeslníkovi říct', function () {
    $company = $this->scene->company;
    People::create($company, 'Jana Nováková', '+420602111222');
    $room = FollowUpTurns::room($company);
    $handoff = FollowUpTurns::handoff($company, $room);
    Outbound::silent($company, (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room)));

    $result = FollowUpTurns::close($this->scene, $handoff);

    expect($result)->toBe(CloseHandoffTool::blockedFor('Jana Nováková', CustomerFollowUp::SILENT))->toContain('Jana Nováková')
        ->and(FollowUpTurns::turns($company))->toBe([]);
    FollowUpTurns::assertNoJob();
});

it('„mluvím jen já“ zapnuté po zavření: bez modelu a bez druhé šablony, řemeslník se dozví pravdu', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($company, $room), FollowUpTurns::PLAIN);
    $job = FollowUpTurns::job();
    Outbound::silent($company, (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room)));

    $model = FollowUpTurns::run($job, []);

    expect(FollowUpTurns::turns($company))->toHaveCount(1)
        ->and(FollowUpTurns::turns($company)[0])->state->toBe('failed')->error->toBe('not_started')
        ->and($model->prompts())->toBe([])
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company)[1]['payload']['customer_notified'])->toBeFalse()
        ->and(Queue::pushed(RunFollowUpTurn::class))->toHaveCount(1);
});

it('zpráva zákazníka zmizela už při zavření: tah se nespustí a věta nese jeho jméno', function () {
    $company = $this->scene->company;
    People::create($company, 'Jana Nováková', '+420602111222');
    $handoff = FollowUpTurns::handoff($company, FollowUpTurns::room($company));
    DB::connection('pgsql_owner')->table('proposals')->where('id', $handoff)->update(['payload' => DB::raw("jsonb_set(payload, '{last_input_id}', to_jsonb('".Str::uuid7()."'::text))")]);

    $result = FollowUpTurns::close($this->scene, $handoff);

    expect($result)->toBe(CloseHandoffTool::blockedFor('Jana Nováková', CustomerFollowUp::NO_INPUT))->toContain('Jana Nováková');
    FollowUpTurns::assertNoJob();
});

it('překážka vznikla až po slibu: job se spustí a řemeslník dostane předání, zákazník nic', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    $handoff = FollowUpTurns::handoff($company, $room);
    $result = FollowUpTurns::close($this->scene, $handoff, FollowUpTurns::PLAIN, meanwhile: fn () => Outbound::silent($company, (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room))));

    expect($result)->toBe(CloseHandoffTool::closedFor(null));
    $model = FollowUpTurns::run(FollowUpTurns::job(), []);

    expect($model->prompts())->toBe([])
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(FollowUpTurns::turns($company)[0]->error)->toBe('not_started')
        ->and(Turns::handoffs($company)[1]['payload']['customer_notified'])->toBeFalse();
});

it('místnost bez člověka: tah se nespustí a Bára to řekne po pravdě', function () {
    $company = $this->scene->company;
    $source = Rooms::receive($company, new IncomingMessage('sms', 'test', 'ongoing', FollowUpTurns::ASKED, conversationKey: 'test'));

    $result = FollowUpTurns::close($this->scene, FollowUpTurns::handoff($company, (string) $source->roomId));

    expect($result)->toBe(CloseHandoffTool::SETTLED.' '.CustomerFollowUp::NO_PERSON)
        ->and(FollowUpTurns::turns($company))->toBe([]);
    FollowUpTurns::assertNoJob();
});

it('zpráva přišla kanálem, kterým režim neodpovídá: tah se nespustí a Bára to řekne po pravdě', function () {
    $company = $this->scene->company;
    People::create($company, 'Jana Nováková', '+420602111222');
    $handoff = FollowUpTurns::handoff($company, FollowUpTurns::room($company));
    DB::connection('pgsql_owner')->table('room_messages')->where('id', Turns::handoffs($company)[0]['payload']['last_input_id'])->update(['channel' => 'phone']);

    $result = FollowUpTurns::close($this->scene, $handoff);

    expect($result)->toBe(CloseHandoffTool::blockedFor('Jana Nováková', CustomerFollowUp::NO_INPUT));
    FollowUpTurns::assertNoJob();
});

it('přesměrovaná místnost: tah běží v cílové místnosti a odpověď jde tam', function () {
    $company = $this->scene->company;
    $source = Rooms::receive($company, new IncomingMessage('sms', 'test', 'ongoing', FollowUpTurns::ASKED, conversationKey: 'test'));
    $handoff = FollowUpTurns::handoff($company, (string) $source->roomId);
    $person = People::create($company, 'Jana', '+420731000111');
    $target = CompanyActions::run($company, new AssignRoom($source->roomId, $person))->data['room_id'];

    $result = FollowUpTurns::close($this->scene, $handoff, FollowUpTurns::PLAIN);
    $job = FollowUpTurns::job();
    FollowUpTurns::run($job, [ReplyTurns::call('Řemeslník se ozve.'), ReplyTurns::checkPasses()]);

    expect($result)->toBe(CloseHandoffTool::closedFor('Jana'))
        ->and($job->subjectId)->toBe($target)
        ->and(FollowUpTurns::turns($company)[0]->subject_id)->toBe($target)
        ->and(FollowUpTurns::outbound($company, $target))->toContain('Řemeslník se ozve.');
});

it('vzkaz jde: věta řemeslníkovi nese jméno zákazníka a tah vznikne', function () {
    $company = $this->scene->company;
    People::create($company, 'Jana Nováková', '+420602111222');
    $handoff = FollowUpTurns::handoff($company, FollowUpTurns::room($company));

    $result = FollowUpTurns::close($this->scene, $handoff, FollowUpTurns::PLAIN);

    expect($result)->toBe(CloseHandoffTool::closedFor('Jana Nováková'))->toContain('Jana Nováková')
        ->and(FollowUpTurns::job()->proposalId)->toBe($handoff);
});

it('„nic mu nepiš“: zavře se, tah nevznikne, kurzor se nezmění a řemeslník ví, koho se to týkalo', function () {
    $company = $this->scene->company;
    People::create($company, 'Jana Nováková', '+420602111222');
    $room = FollowUpTurns::room($company);
    $handoff = FollowUpTurns::handoff($company, $room);
    $before = app(TurnCursor::class)->answeredUntil($company->id, AssistantMode::Customer, 'room', $room);

    $result = FollowUpTurns::close($this->scene, $handoff, 'Nic mu nepiš.', tell: false);

    FollowUpTurns::assertNoJob();
    expect($result)->toBe(CloseHandoffTool::keptFor('Jana Nováková'))->toContain('Jana Nováková')
        ->and(Proposals::load($company, $handoff)->status)->toBe(ProposalStatus::Answered)
        ->and(FollowUpTurns::turns($company))->toBe([])
        ->and(app(TurnCursor::class)->answeredUntil($company->id, AssistantMode::Customer, 'room', $room))->toBe($before)
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'proposal.answer_relay_requested')->count()))->toBe(0);
});

it('odpověď vlastními slovy přes POST …/answer žádný tah nespustí a událost nese aktéra řemeslníka', function () {
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $handoff = FollowUpTurns::handoff($company, FollowUpTurns::room($company));

    $this->withToken($token)->postJson("/api/companies/{$companyId}/proposals/{$handoff}/answer", ['answer' => ['text' => FollowUpTurns::DISCOUNT]], IdempotencyKey::header((string) Str::uuid7()))->assertSuccessful();
    app(EventConsumers::class)->run();

    $event = CompanyContext::run($companyId, fn () => DB::table('domain_events')->where('type', 'proposal.answered')->where('aggregate_id', $handoff)->sole());
    expect($event->actor_kind)->toBe('tradesman')
        ->and(FollowUpTurns::turns($company))->toBe([]);
    FollowUpTurns::assertNoJob();
});

it('odpověď z karty se za odpověď přes Báru nevydá: stejný člověk, jen zavřené předání dostane tah a jen jeho slova', function () {
    $company = $this->scene->company;
    $carded = FollowUpTurns::handoff($company, FollowUpTurns::room($company, '+420602111333'));
    $room = FollowUpTurns::room($company);
    $closed = FollowUpTurns::handoff($company, $room);

    Proposals::answer($company, $this->scene->workerId, $carded, ['text' => 'Tohle je jen pro tebe.']);
    FollowUpTurns::close($this->scene, $closed, FollowUpTurns::PLAIN);
    $prompt = FollowUpTurns::turnPrompt(FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Řemeslník se ozve.'), ReplyTurns::checkPasses()]));

    expect(FollowUpTurns::job()->proposalId)->toBe($closed)
        ->and(Turns::inputsOf($prompt))->not->toContain('Tohle je jen pro tebe.')
        ->and($prompt->system)->not->toContain('Tohle je jen pro tebe.');
});

it('akcí zavření odpoví jen parťák za uživatele, řemeslník se tudy za Báru nevydá', function () {
    $company = $this->scene->company;
    $handoff = FollowUpTurns::handoff($company, FollowUpTurns::room($company));

    $result = app(Actions::class)->run(Actor::tradesman($company->id, $this->scene->workerId)->under(VerdictCeiling::explicit()), new AnswerInConversation($handoff, FollowUpTurns::PLAIN), (string) Str::uuid7());

    expect($result->rejectionCode(''))->toBe('answer_by_tradesman');
});

it('navazující tah ke starší zprávě kurzor nevrátí a na novější zprávu Bára neodpoví podruhé', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    $handoff = FollowUpTurns::handoff($company, $room);
    $newer = Rooms::sms($company, '+420602111222', 'A kdy?');
    FakeModel::swap([ReplyTurns::call('Hned to zjistím.'), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);
    FollowUpTurns::close($this->scene, $handoff, FollowUpTurns::PLAIN);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Řemeslník se ozve.'), ReplyTurns::checkPasses()]);
    $model = FakeModel::swap([]);

    expect(FollowUpTurns::turns($company)[0]->state)->toBe('done')
        ->and(app(TurnCursor::class)->answeredUntil($company->id, AssistantMode::Customer, 'room', $room))->toBe($newer->messageId)
        ->and(Turns::run($company, $room))->toBeFalse()
        ->and($model->prompts())->toBe([])
        ->and(Turns::all($company))->toHaveCount(4);
});

it('stažená odpověď navazujícího tahu původní tah znovu neotevře', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($company, $room), FollowUpTurns::PLAIN);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Řemeslník se ozve.'), ReplyTurns::checkPasses()]);
    $turns = Turns::all($company);

    app(TurnCursor::class)->reopen($company->id, AssistantMode::Customer, 'room', $room, [$turns[0]->last_input_id]);

    expect(array_filter(array_column(Turns::all($company), 'reopened_at')))->toBe([]);
});

// Denní strop tahů (#235, review #1127 L4): navazující tah se slovy řemeslníka strop nezastaví, i když na něm zákazník je.
it('po stropu tahů zákazníka navazující tah s odpovědí řemeslníka model zavolá a odpověď odejde', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    $answered = CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $room)->orderByDesc('created_at')->orderByDesc('id')->value('id'));
    DB::connection(Connections::OWNER)->table('assistant_turns')->insert(array_map(fn () => [
        'id' => (string) Str::uuid7(), 'company_id' => $company->id, 'mode' => 'customer', 'subject_type' => 'room', 'subject_id' => $room,
        'trigger' => 'message', 'last_input_id' => $answered, 'agent_version' => 'test-1', 'state' => 'done',
    ], range(1, DailyTurnCap::PER_DAY)));
    Rooms::sms($company, '+420602111222', FollowUpTurns::ASKED);
    $capped = FakeModel::swap([]);
    Turns::run($company, $room);
    $handoff = CompanyContext::run($company->id, fn () => DB::table('proposals')->where('subject_id', $room)->where('type', 'question')->value('id'));
    FollowUpTurns::close($this->scene, $handoff, FollowUpTurns::PLAIN);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Řemeslník si to projde a ozve se vám.'), ReplyTurns::checkPasses()]);

    expect($capped->prompts())->toBe([])
        ->and($model->prompts())->not->toBe([])
        ->and(Turns::handoffs($company)[0]['payload']['reason'])->toBe('daily_turn_cap')
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT, 'Řemeslník si to projde a ozve se vám.']);
});

// Úsporný režim (#1121, review #1132 S2): navazující tah se slovy řemeslníka spustil řemeslník, pojistka ho pustí
// s modelem jako denní strop a jeho slova k zákazníkovi dojdou.
it('v úsporném režimu navazující tah se slovy řemeslníka model zavolá a odpověď zákazníkovi odejde', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($company, $room), FollowUpTurns::PLAIN);
    CompanyActions::run($company, SwitchReducedMode::enter(HardCapReason::NAME));

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Řemeslník si to projde a ozve se vám.'), ReplyTurns::checkPasses()]);

    expect($model->prompts())->not->toBe([])
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT, 'Řemeslník si to projde a ozve se vám.'])
        ->and(Turns::handoffs($company))->toHaveCount(1);
});
