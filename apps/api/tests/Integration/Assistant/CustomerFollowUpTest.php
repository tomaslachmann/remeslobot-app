<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\Gate\FollowUp\FollowUpStep;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\CloseHandoff\CloseHandoffTool;
use App\Domain\Assistant\Tools\HoldAppointment\HoldAppointmentTool;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Actions\AnswerInConversation;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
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

const FOLLOW_UP_DISCOUNT = 'Řekni mu, že slevu dám, pošlu mu nabídku.';

const FOLLOW_UP_PLAIN = 'Řekni mu, že si to projdu a ozvu se.';

const FOLLOW_UP_ASKED = 'Dostanu slevu?';

/** Zákazník napsal a Bára si nevěděla rady: šablona předání a otázka řemeslníkovi; vrátí ID předání. */
function followUpHandoff(Company $company, string $room): string
{
    FakeModel::swap([Reply::withText('Tohle nevím.')]);
    Turns::run($company, $room);

    return CompanyContext::run($company->id, fn () => Proposal::query()->where('subject_id', $room)->where('type', 'question')->orderByDesc('created_at')->firstOrFail()->id);
}

function followUpRoom(Company $company, string $phone = '+420602111222'): string
{
    return (string) Rooms::sms($company, $phone, FOLLOW_UP_ASKED)->roomId;
}

/** Řemeslník v rozhovoru odpoví a Bára předání zavře; události projdou konzumenty. Vrátí výsledek nástroje. */
function followUpClose(Appointments $scene, string $handoff, string $said = FOLLOW_UP_DISCOUNT): string
{
    $model = TradesmanTurns::ask($scene, $said, [Reply::withToolCall(CloseHandoffTool::NAME, ['proposal_id' => $handoff, 'said' => $said], id: 'call_close'), Reply::withText('Hotovo.')]);
    app(EventConsumers::class)->run();

    return explode("\n\n", ReplyTurns::results($model)[0][0])[0];
}

function followUpJob(): RunAssistantTurn
{
    return Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->followUpOf !== null)->sole();
}

function followUpNoJob(): void
{
    Queue::assertNotPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->followUpOf !== null);
}

/** @param  list<Reply>  $replies */
function followUpRun(RunAssistantTurn $job, array $replies): FakeModel
{
    $model = FakeModel::swap($replies);
    $job->handle(app(AssistantTurns::class));

    return $model;
}

function followUpTurnPrompt(FakeModel $model): Prompt
{
    return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN))[0];
}

/** @return list<object> navazující tahy firmy */
function followUpTurns(Company $company): array
{
    return array_values(array_filter(Turns::all($company), fn (object $turn) => $turn->trigger === 'proposal'));
}

function followUpOutbound(Company $company, string $room): array
{
    return array_column(Turns::outbound($company, $room), 'body');
}

/** @return list<object> karty schválení firmy */
function followUpCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->get()->all());
}

it('sleva z jeho slov jde přes kartu: žádná druhá šablona předání ani nová otázka, kontrola zná jeho slova', function () {
    $company = $this->scene->company;
    $room = followUpRoom($company);
    $handoff = followUpHandoff($company, $room);
    followUpClose($this->scene, $handoff);

    $model = followUpRun(followUpJob(), [ReplyTurns::call('Řemeslník vám slevu dá a pošle vám nabídku.', [['kind' => 'relayed_terms']]), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    expect(followUpOutbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT, ReplyTurns::PENDING_TEXT])
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(followUpCards($company))->toHaveCount(1)
        ->and(json_decode(followUpCards($company)[0]->payload, true)['command']['input']['reply']['text'])->toBe('Řemeslník vám slevu dá a pošle vám nabídku.')
        ->and($model->remaining())->toBe(1)
        ->and(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0]))->toEqual([
            ['kind' => 'relayed_terms', 'rests_on' => 'tradesman_words'],
            ['kind' => 'tradesman_words', 'content' => ['said' => FOLLOW_UP_DISCOUNT]],
        ]);
});

it('po schválení karty dostane zákazník přesně text, který řemeslník viděl', function () {
    $company = $this->scene->company;
    $room = followUpRoom($company);
    followUpClose($this->scene, followUpHandoff($company, $room));
    followUpRun(followUpJob(), [ReplyTurns::call('Řemeslník vám slevu dá.', [['kind' => 'relayed_terms']]), ReplyTurns::checkPasses()]);

    Proposals::answer($company, Proposals::tradesman($company), followUpCards($company)[0]->id, ['decision' => 'approve']);
    app(EventConsumers::class)->run();

    expect(followUpOutbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT, ReplyTurns::PENDING_TEXT, 'Řemeslník vám slevu dá.']);
});

it('co cenu, termín ani slevu neříká, odejde samo a řemeslník žádnou kartu nedostane', function () {
    $company = $this->scene->company;
    $room = followUpRoom($company);
    followUpClose($this->scene, followUpHandoff($company, $room), FOLLOW_UP_PLAIN);

    followUpRun(followUpJob(), [ReplyTurns::call('Řemeslník si to projde a ozve se vám.'), ReplyTurns::checkPasses()]);

    expect(followUpOutbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT, 'Řemeslník si to projde a ozve se vám.'])
        ->and(followUpCards($company))->toBe([]);
});

it('tvrzení o jeho slovech v běžném tahu nemá oporu, i když ho model pošle', function () {
    $company = $this->scene->company;
    $room = followUpRoom($company);
    $model = FakeModel::swap([ReplyTurns::call('Slevu dostanete.', [['kind' => 'relayed_terms']]), ReplyTurns::call('Zeptám se řemeslníka.'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(followUpCards($company))->toBe([])
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0]))->toBe([]);
});

it('vstupem jsou jen jeho slova, v historii je, co zákazník dostal, a vyřízená zpráva znovu nepřijde', function () {
    $company = $this->scene->company;
    $room = followUpRoom($company);
    followUpClose($this->scene, followUpHandoff($company, $room), FOLLOW_UP_PLAIN);

    $prompt = followUpTurnPrompt(followUpRun(followUpJob(), [ReplyTurns::call('Řemeslník se ozve.'), ReplyTurns::checkPasses()]));

    expect(Turns::inputsOf($prompt))->toContain(FOLLOW_UP_PLAIN)->toContain('"from":"tradesman_answer"')->not->toContain(FOLLOW_UP_ASKED)
        ->and($prompt->system)->toContain(FOLLOW_UP_ASKED)->toContain(ReplyTurns::HANDOFF_TEXT);
});

it('jeden tah: zopakovaný job druhý nezaloží a kurzor zůstane, nová zpráva zákazníka jde běžnou cestou', function () {
    $company = $this->scene->company;
    $room = followUpRoom($company);
    followUpClose($this->scene, followUpHandoff($company, $room), FOLLOW_UP_PLAIN);
    $job = followUpJob();
    followUpRun($job, [ReplyTurns::call('Řemeslník se ozve.'), ReplyTurns::checkPasses()]);

    followUpRun($job, []);
    Rooms::sms($company, '+420602111222', 'A kdy to bude?');
    $model = FakeModel::swap([ReplyTurns::call('Ozve se vám.'), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);

    expect(followUpTurns($company))->toHaveCount(1)
        ->and(Turns::inputsOf(followUpTurnPrompt($model)))->toContain('A kdy to bude?')->not->toContain(FOLLOW_UP_ASKED);
});

it('v navazujícím tahu brána nic neudělá znovu: podržení ani poptávka nevzniknou', function (string $tool, array $input) {
    $company = $this->scene->company;
    $room = followUpRoom($company);
    followUpClose($this->scene, followUpHandoff($company, $room), FOLLOW_UP_PLAIN);
    $before = DB::connection('pgsql_owner')->table('appointments')->count();

    $model = followUpRun(followUpJob(), [Reply::withToolCall($tool, $input, id: 'call_again'), ReplyTurns::call('Řemeslník se ozve.'), ReplyTurns::checkPasses()]);

    expect(ReplyTurns::results($model)[0][0])->toContain(FollowUpStep::NOT_HERE)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(DB::connection('pgsql_owner')->table('appointments')->count())->toBe($before)
        ->and(followUpOutbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT, 'Řemeslník se ozve.']);
})->with([
    'podržení' => [HoldAppointmentTool::NAME, ['kind' => 'survey', 'parts' => [['starts_at' => '2026-11-12T14:00:00+01:00', 'ends_at' => '2026-11-12T15:00:00+01:00']], 'job_id' => null, 'title' => 'Sleva']],
    'poptávka' => [OpenEnquiryTool::NAME, ['title' => 'Sleva']],
]);

it('když tah selže, zákazník druhou šablonu nedostane a řemeslník ví, že se k němu nic nedostalo', function () {
    $company = $this->scene->company;
    $room = followUpRoom($company);
    followUpClose($this->scene, followUpHandoff($company, $room));

    followUpRun(followUpJob(), [Reply::withText('Nevím, jak to říct.')]);

    expect(followUpOutbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toHaveCount(2)
        ->and(Turns::handoffs($company)[1]['payload']['customer_notified'])->toBeFalse();
});

it('„mluvím jen já“: tah se nespustí a Bára se dozví, co má řemeslníkovi říct', function () {
    $company = $this->scene->company;
    $room = followUpRoom($company);
    $handoff = followUpHandoff($company, $room);
    Outbound::silent($company, (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room)));

    $result = followUpClose($this->scene, $handoff);

    expect($result)->toBe(CloseHandoffTool::SETTLED.' '.CustomerFollowUp::SILENT)
        ->and(followUpTurns($company))->toBe([]);
    followUpNoJob();
});

it('„mluvím jen já“ zapnuté po zavření: job tah nezaloží a znovu to nezkouší', function () {
    $company = $this->scene->company;
    $room = followUpRoom($company);
    followUpClose($this->scene, followUpHandoff($company, $room), FOLLOW_UP_PLAIN);
    $job = followUpJob();
    Outbound::silent($company, (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room)));

    followUpRun($job, []);

    expect(followUpTurns($company))->toBe([])
        ->and(Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $pushed) => $pushed->followUpOf !== null))->toHaveCount(1);
});

it('místnost bez člověka: tah se nespustí a Bára to řekne po pravdě', function () {
    $company = $this->scene->company;
    $source = Rooms::receive($company, new IncomingMessage('sms', 'test', 'ongoing', FOLLOW_UP_ASKED, conversationKey: 'test'));

    $result = followUpClose($this->scene, followUpHandoff($company, (string) $source->roomId));

    expect($result)->toBe(CloseHandoffTool::SETTLED.' '.CustomerFollowUp::NO_PERSON)
        ->and(followUpTurns($company))->toBe([]);
    followUpNoJob();
});

it('přesměrovaná místnost: tah běží v cílové místnosti a odpověď jde tam', function () {
    $company = $this->scene->company;
    $source = Rooms::receive($company, new IncomingMessage('sms', 'test', 'ongoing', FOLLOW_UP_ASKED, conversationKey: 'test'));
    $handoff = followUpHandoff($company, (string) $source->roomId);
    $person = People::create($company, 'Jana', '+420731000111');
    $target = CompanyActions::run($company, new AssignRoom($source->roomId, $person))->data['room_id'];

    $result = followUpClose($this->scene, $handoff, FOLLOW_UP_PLAIN);
    $job = followUpJob();
    followUpRun($job, [ReplyTurns::call('Řemeslník se ozve.'), ReplyTurns::checkPasses()]);

    expect($result)->toBe(CloseHandoffTool::CLOSED)
        ->and($job->subjectId)->toBe($target)
        ->and(followUpTurns($company)[0]->subject_id)->toBe($target)
        ->and(followUpOutbound($company, $target))->toContain('Řemeslník se ozve.');
});

it('POST …/answer žádný tah nespustí a událost nese aktéra řemeslníka', function () {
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $handoff = followUpHandoff($company, followUpRoom($company));

    $this->withToken($token)->postJson("/api/companies/{$companyId}/proposals/{$handoff}/answer", ['answer' => ['text' => FOLLOW_UP_DISCOUNT]], IdempotencyKey::header((string) Str::uuid7()))->assertSuccessful();
    app(EventConsumers::class)->run();

    $event = CompanyContext::run($companyId, fn () => DB::table('domain_events')->where('type', 'proposal.answered')->where('aggregate_id', $handoff)->sole());
    expect($event->actor_kind)->toBe('tradesman')
        ->and(followUpTurns($company))->toBe([]);
    followUpNoJob();
});

it('odpověď z karty se za odpověď přes Báru nevydá: stejný člověk, jen zavřené předání dostane tah a jen jeho slova', function () {
    $company = $this->scene->company;
    $carded = followUpHandoff($company, followUpRoom($company, '+420602111333'));
    $room = followUpRoom($company);
    $closed = followUpHandoff($company, $room);

    Proposals::answer($company, $this->scene->workerId, $carded, ['text' => 'Tohle je jen pro tebe.']);
    followUpClose($this->scene, $closed, FOLLOW_UP_PLAIN);
    $prompt = followUpTurnPrompt(followUpRun(followUpJob(), [ReplyTurns::call('Řemeslník se ozve.'), ReplyTurns::checkPasses()]));

    expect(followUpJob()->followUpOf)->toBe($closed)
        ->and(Turns::inputsOf($prompt))->not->toContain('Tohle je jen pro tebe.')
        ->and($prompt->system)->not->toContain('Tohle je jen pro tebe.');
});

it('akcí zavření odpoví jen parťák za uživatele, řemeslník se tudy za Báru nevydá', function () {
    $company = $this->scene->company;
    $handoff = followUpHandoff($company, followUpRoom($company));

    $result = app(Actions::class)->run(Actor::tradesman($company->id, $this->scene->workerId)->under(VerdictCeiling::explicit()), new AnswerInConversation($handoff, FOLLOW_UP_PLAIN), (string) Str::uuid7());

    expect($result->rejectionCode(''))->toBe('answer_by_tradesman');
});

it('běží jiný tah: job ho dokončí a navazující tah zkusí znovu', function () {
    $company = $this->scene->company;
    $room = followUpRoom($company);
    followUpClose($this->scene, followUpHandoff($company, $room), FOLLOW_UP_PLAIN);
    $input = Rooms::sms($company, '+420602111222', 'A kdy?');
    app(TurnJournal::class)->start($company->id, AssistantMode::Customer, 'room', $room, null, (string) $input->messageId, 'v');

    followUpRun(followUpJob(), [Reply::withText('Předám.')]);

    expect(followUpTurns($company))->toBe([])
        ->and(Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->followUpOf !== null))->toHaveCount(2);
});

it('job, který vypršel před založením tahu, navazující tah neztratí a zkusí další kolo', function () {
    $company = $this->scene->company;
    followUpClose($this->scene, followUpHandoff($company, followUpRoom($company)), FOLLOW_UP_PLAIN);
    $job = followUpJob();

    $job->failed(new MaxAttemptsExceededException('Job vypršel ve frontě.'));

    Queue::assertNotPushed(RecoverAssistantTurn::class);
    expect(Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $pushed) => $pushed->followUpOf === $job->followUpOf && $pushed->round === 1))->toHaveCount(1);
});

it('slova zmizela před tahem (výmaz): tah skončí bez šablony a řemeslník dostane otázku', function () {
    $company = $this->scene->company;
    $room = followUpRoom($company);
    $handoff = followUpHandoff($company, $room);
    followUpClose($this->scene, $handoff, FOLLOW_UP_PLAIN);
    app(CustomerFollowUp::class)->start($company->id, AssistantMode::Customer, 'room', $room, $handoff);
    DB::connection('pgsql_owner')->table('proposals')->where('id', $handoff)->update(['answer' => '{}']);
    $model = FakeModel::swap([]);

    Turns::run($company, $room);

    expect($model->prompts())->toBe([])
        ->and(followUpOutbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company)[1]['payload']['customer_notified'])->toBeFalse();
});
