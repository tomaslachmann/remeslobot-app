<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\Gate\CustomerScope\CustomerScopeStep;
use App\Domain\Assistant\Modes\Customer\CustomerMode;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\EnquiryBrief\Customer\UpdateEnquiryBriefTool;
use App\Domain\Assistant\Tools\EnquiryBrief\Tradesman\UpdateJobBriefTool;
use App\Domain\Assistant\Tools\ListJobs\ListJobsTool;
use App\Domain\Assistant\Tools\NotesTool;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Actions\OpenEnquiry;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;

/*
 * Zápis poptávky v tahu (#1197, návrh #1196 §3.3): Bára ho v tahu zákazníka píše nástrojem `update_enquiry_brief`
 * akcí `KeepEnquiryBrief`; strana firmy má `update_job_brief` (`JobBriefToolTest`). Hranice hlídá kód: zakázka zákazníka
 * místnosti (#1188), zápis není opora kontroly tvrzení ani paměť, pracovní rozpočet ho nepočítá (#1189) a píše se až po ostatních
 * nástrojích. Co Bára do zápisu napíše, posuzuje model (eval `customer-enquiry-brief`), ne tenhle test.
 */

uses(CleanDatabase::class);

const BRIEF_ABOUT = 'Vinyl do obýváku, asi 20 m². Cena 9 000 Kč, zaměření v úterý v 10:00.';

beforeEach(function () {
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->scene = Appointments::scene();
});

afterEach(fn () => Turns::repairInserts());

function briefCall(string $jobId, string $about = BRIEF_ABOUT, string $id = 'call_brief'): Reply
{
    return Reply::withToolCall(UpdateEnquiryBriefTool::NAME, ['job_id' => $jobId, 'about' => $about, 'open' => 'Podklad zatím neznám.'], id: $id);
}

/** @return list<Reply|Closure> tah zákazníka scény s odpověďmi `$replies` */
function briefTurn(Appointments $scene, array $replies): FakeModel
{
    $model = FakeModel::swap([...$replies, ReplyTurns::forcedFails()]);
    Turns::run($scene->company, HoldTurns::room($scene));

    return $model;
}

function briefAbout(Appointments $scene, ?string $jobId = null): ?string
{
    return CompanyContext::run($scene->company->id, fn () => EnquiryBrief::ofJob($jobId ?? $scene->jobId)?->about);
}

it('zákazník: zápis jde akcí k otevřené zakázce zákazníka místnosti a výsledek jeho text neopakuje', function () {
    $scene = $this->scene;

    $model = briefTurn($scene, [briefCall($scene->jobId), Reply::withText('Vyřídím.')]);
    $step = CompanyContext::run($scene->company->id, fn () => DB::table('assistant_turn_steps')->where('kind', 'tool_result')->where('tool_call_id', 'call_brief')->sole());
    $command = CompanyContext::run($scene->company->id, fn () => DB::table('action_invocations')->where('id', $step->action_invocation_id)->value('command_type'));

    expect(briefAbout($scene))->toBe(BRIEF_ABOUT)
        ->and($command)->toBe(KeepEnquiryBrief::class)
        ->and(ReplyTurns::results($model)[0][0])->toStartWith('Zápis poptávky (job_id '.$scene->jobId.') je přepsaný. Je to podklad pro řemeslníka a další tahy, ne opora pro cenu, čas ani slib.')->not->toContain('9 000');
});

it('zákazník: zakázka jiného zákazníka brána odmítne a zápis nevznikne', function () {
    $scene = $this->scene;
    $other = $scene->otherCustomer();
    BlindFake::knows($other->jobId, 'test chyby: zakázka jiného zákazníka, kterou model v místnosti nevidí; fake ji posílá schválně a brána ji má odmítnout');

    $model = briefTurn($scene, [briefCall($other->jobId), Reply::withText('Vyřídím.')]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(CustomerScopeStep::OTHER_CUSTOMER)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(briefAbout($scene, $other->jobId))->toBeNull();
});

it('zákazník: neznámá nebo uzavřená zakázka není mezi otevřenými a zápis nevznikne', function (Closure $job) {
    $scene = $this->scene;

    $jobId = $job($scene);
    BlindFake::knows($jobId, 'test chyby: neznámá nebo uzavřená zakázka mezi otevřenými v promptu není; fake ji posílá schválně a nástroj ji má odmítnout');

    $model = briefTurn($scene, [briefCall($jobId), Reply::withText('Vyřídím.')]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(UpdateEnquiryBriefTool::NOT_OPEN)
        ->and(CompanyContext::run($scene->company->id, fn () => EnquiryBrief::query()->count()))->toBe(0);
})->with([
    'neznámé id' => [fn (Appointments $scene) => '01a1f000-0000-7000-8000-000000000000'],
    'uzavřená' => [fn (Appointments $scene) => HoldTurns::withoutOpenJob($scene)->jobId],
]);

it('zápis není opora kontroly tvrzení: kontrola ho nedostane, cena a čas z něj neodejdou', function () {
    $scene = $this->scene;

    $model = briefTurn($scene, [
        briefCall($scene->jobId),
        ReplyTurns::call('Bude to 9 000 Kč a přijedeme v úterý v 10:00.'), ReplyTurns::checkFinds('9 000 Kč', 'v úterý v 10:00'),
        Reply::withText('Vyřídím.'),
    ]);
    $input = ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0]);

    expect(json_encode([$input['claims'], $input['facts']], JSON_UNESCAPED_UNICODE))->not->toContain('9 000')->not->toContain('Vinyl')
        ->and($input['facts'])->toBe([])
        ->and(json_encode(Turns::outbound($scene->company, HoldTurns::room($scene)), JSON_UNESCAPED_UNICODE))->not->toContain('9 000')
        ->and(ReplyTurns::results($model)[1][0])->not->toContain(sprintf(TurnContext::NOTES_BEHIND, UpdateEnquiryBriefTool::NAME));
});

it('zápis se sám nestane pamětí ani kartou řemeslníka', function () {
    $scene = $this->scene;

    briefTurn($scene, [briefCall($scene->jobId), Reply::withText('Vyřídím.')]);
    $fromBrief = CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->where('tool_call_id', 'call_brief')->count());
    // Tah sám návrh mít může (předání po vynucené odpovědi); text zápisu v žádném není.
    $withBrief = CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->whereRaw('payload::text like ?', ['%Vinyl do obýváku%'])->count());

    expect($fromBrief)->toBe(0)
        ->and(CompanyContext::run($scene->company->id, fn () => DB::table('memories')->count()))->toBe(0)
        ->and($withBrief)->toBe(0);
});

it('zápis nebere radu: po čtyřech čteních a zápisu výsledek k odpovědi ještě netlačí', function () {
    $scene = $this->scene;
    $reads = array_map(fn (int $i) => Reply::withToolCall(ListJobsTool::NAME, ['query' => "práce {$i}"], id: "call_jobs_{$i}"), range(1, 4));

    $model = briefTurn($scene, [...$reads, briefCall($scene->jobId), Reply::withText('Vyřídím.')]);
    [$text] = ReplyTurns::results($model)[4];

    expect($text)->not->toContain('Dokonči konverzaci')
        ->and($text)->not->toContain('V tomto tahu');
});

it('krok po zápisu: výsledky připomenou zápis přepsat, po přepsání už ne', function () {
    $scene = $this->scene;
    $behind = sprintf(TurnContext::NOTES_BEHIND, UpdateEnquiryBriefTool::NAME);

    $model = briefTurn($scene, [
        briefCall($scene->jobId, 'Vinyl.'), Reply::withToolCall(ListJobsTool::NAME, [], id: 'call_jobs'),
        briefCall($scene->jobId, 'Vinyl, 20 m².', 'call_brief_2'), Reply::withText('Vyřídím.'),
    ]);
    $results = array_column(ReplyTurns::results($model), 0);

    expect($results[0])->not->toContain($behind)
        ->and($results[1])->toContain($behind)
        ->and($results[2])->not->toContain($behind)
        ->and(briefAbout($scene))->toBe('Vinyl, 20 m².');
});

it('tah bez zápisu: po uspěvším nástroji u poptávky výsledek připomene zápis, po zápisu už ne (#1197, živé ověření)', function () {
    $scene = $this->scene;
    $behind = sprintf(TurnContext::NOTES_BEHIND, UpdateEnquiryBriefTool::NAME);

    $model = briefTurn($scene, [
        Reply::withToolCall(ListJobsTool::NAME, [], id: 'call_jobs'),
        Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => 'Obložení schodů', 'separate_job' => true], id: 'call_enquiry'),
        briefCall($scene->jobId, 'Vinyl, zaměření podržené.', 'call_brief'),
        Reply::withText('Vyřídím.'),
    ]);
    $results = array_column(ReplyTurns::results($model), 0);

    expect($results[0])->not->toContain($behind)
        ->and($results[1])->toContain($behind)
        ->and($results[2])->not->toContain($behind);
});

it('nástroj u poptávky, který neuspěl, zápis nepřipomene: poptávka nad denním stropem nevznikla', function () {
    $scene = $this->scene;
    $behind = sprintf(TurnContext::NOTES_BEHIND, UpdateEnquiryBriefTool::NAME);
    // Denní strop poptávek zákazníka (#235) naplní stejná akce jako nástroj; poptávka scény se do něj může počítat taky.
    foreach (range(1, OpenEnquiry::PER_DAY) as $i) {
        app(Actions::class)->run(Actor::assistant($scene->company->id), new OpenEnquiry($scene->customerId, "Práce {$i}", 'sms', HoldTurns::room($scene), 'seed'), 'test:enquiry:'.Str::uuid7());
    }

    $model = briefTurn($scene, [
        Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => 'Obložení schodů', 'separate_job' => true], id: 'call_enquiry'),
        Reply::withToolCall(ListJobsTool::NAME, [], id: 'call_jobs'),
        Reply::withText('Vyřídím.'),
    ]);
    $results = ReplyTurns::results($model);

    expect($results[0][1])->toBeTrue()
        ->and($results[0][0])->toStartWith('Poptávku nešlo založit')->not->toContain($behind)
        ->and($results[1][0])->not->toContain($behind);
});

it('zápis má každá strana vlastním nástrojem: zákazník a telefon update_enquiry_brief, řemeslník a Hlídač update_job_brief', function () {
    $notes = fn (AssistantMode $mode) => array_values(array_map(
        fn (TurnTool $tool) => $tool->name(),
        array_filter(app(TurnTools::class)->forMode($mode), fn (TurnTool $tool) => $tool instanceof NotesTool),
    ));

    expect($notes(AssistantMode::Customer))->toBe([UpdateEnquiryBriefTool::NAME])
        ->and($notes(AssistantMode::Tradesman))->toBe([UpdateJobBriefTool::NAME])
        ->and($notes(AssistantMode::Watcher))->toBe([UpdateJobBriefTool::NAME])
        ->and($notes(AssistantMode::Phone))->toBe([UpdateEnquiryBriefTool::NAME]);
});

it('pokyny režimu zákazník vedou k zápisu poptávky a k rozdělaným zakázkám v kontextu (část 3)', function () {
    // Klíč místnosti v backticku, jak ho pokyny píšou: holé `open_jobs` by našlo i nástroj list_jobs.
    expect(app(CustomerMode::class)->instructions())
        ->toContain(UpdateEnquiryBriefTool::NAME, '`open_jobs`', '`has_address`', OpenEnquiryTool::NAME.', i když', 'separate_job', AskTradesmanTool::NAME.' a zákazníkovi řekni');
});
