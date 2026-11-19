<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Gate\CustomerScope\CustomerScopeStep;
use App\Domain\Assistant\Tools\EnquiryBrief\Customer\UpdateEnquiryBriefTool;
use App\Domain\Assistant\Tools\EnquiryBrief\EnquiryBriefWrite;
use App\Domain\Assistant\Tools\EnquiryBrief\Tradesman\UpdateJobBriefTool;
use App\Domain\Assistant\Tools\OpenJobs\OpenJobsTool;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;

/*
 * Zápis poptávky v tahu (#1197, návrh #1196 §3.3): Bára ho píše nástrojem strany (zákazník `update_enquiry_brief`,
 * řemeslník a Hlídač `update_job_brief`) akcí `KeepEnquiryBrief`. Hranice hlídá kód: zakázka zákazníka místnosti
 * (#1188), zápis není opora kontroly tvrzení ani paměť, rada volání ho nepočítá (#1189) a píše se až po ostatních
 * nástrojích. Co Bára do zápisu napíše, posuzuje model (eval `customer-enquiry-brief`), ne tenhle test.
 */

uses(CleanDatabase::class);

const BRIEF_ABOUT = 'Vinyl do obýváku, asi 20 m². Cena 9 000 Kč, zaměření v úterý v 10:00.';

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->scene = Appointments::scene();
});

afterEach(fn () => Turns::repairInserts());

function briefCall(string $jobId, string $about = BRIEF_ABOUT, string $id = 'call_brief', string $tool = UpdateEnquiryBriefTool::NAME): Reply
{
    return Reply::withToolCall($tool, ['job_id' => $jobId, 'about' => $about, 'open' => 'Podklad zatím neznám.'], id: $id);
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
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(sprintf(EnquiryBriefWrite::WRITTEN, $scene->jobId))->not->toContain('9 000');
});

it('zákazník: zakázka jiného zákazníka brána odmítne a zápis nevznikne', function () {
    $scene = $this->scene;
    $other = $scene->otherCustomer();

    $model = briefTurn($scene, [briefCall($other->jobId), Reply::withText('Vyřídím.')]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(CustomerScopeStep::OTHER_CUSTOMER)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(briefAbout($scene, $other->jobId))->toBeNull();
});

it('zákazník: neznámá nebo uzavřená zakázka není mezi otevřenými a zápis nevznikne', function (Closure $job) {
    $scene = $this->scene;

    $model = briefTurn($scene, [briefCall($job($scene)), Reply::withText('Vyřídím.')]);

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
        ->and(json_encode(Turns::outbound($scene->company, HoldTurns::room($scene)), JSON_UNESCAPED_UNICODE))->not->toContain('9 000');
});

it('zápis se sám nestane pamětí ani kartou řemeslníka', function () {
    $scene = $this->scene;
    $before = CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->count());

    briefTurn($scene, [briefCall($scene->jobId), Reply::withText('Vyřídím.')]);
    $fromBrief = CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->where('tool_call_id', 'call_brief')->count());

    expect($fromBrief)->toBe(0)
        ->and(CompanyContext::run($scene->company->id, fn () => DB::table('memories')->count()))->toBe(0)
        ->and(CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->count()))->toBeGreaterThanOrEqual($before);
});

it('rada volání zápis nepočítá, pojistka ano', function () {
    $scene = $this->scene;
    $reads = array_map(fn (int $i) => Reply::withToolCall(OpenJobsTool::NAME, [], id: "call_jobs_{$i}"), range(1, 4));

    $model = briefTurn($scene, [...$reads, briefCall($scene->jobId), Reply::withText('Vyřídím.')]);
    [$text] = ReplyTurns::results($model)[4];

    expect($text)->toEndWith('V tomto tahu ti zbývá volání nástrojů: '.(Turns::customerLimit() - 5).'.')
        ->and($text)->not->toContain('Dokonči konverzaci');
});

it('krok po zápisu: výsledky připomenou zápis přepsat, po přepsání už ne', function () {
    $scene = $this->scene;
    $behind = 'Po posledním zápisu přes '.UpdateEnquiryBriefTool::NAME;

    $model = briefTurn($scene, [
        briefCall($scene->jobId, 'Vinyl.'), Reply::withToolCall(OpenJobsTool::NAME, [], id: 'call_jobs'),
        briefCall($scene->jobId, 'Vinyl, 20 m².', 'call_brief_2'), Reply::withText('Vyřídím.'),
    ]);
    $results = array_column(ReplyTurns::results($model), 0);

    expect($results[0])->not->toContain($behind)
        ->and($results[1])->toContain($behind)
        ->and($results[2])->not->toContain($behind)
        ->and(briefAbout($scene))->toBe('Vinyl, 20 m².');
});

it('řemeslník: update_job_brief přepíše zápis zakázky firmy, neznámou zakázku odmítne', function () {
    $scene = $this->scene;

    TradesmanTurns::ask($scene, 'U Horákové jsem byl, je to 22 metrů.', [briefCall($scene->jobId, 'Vinyl, 22 m² podle řemeslníka.', tool: UpdateJobBriefTool::NAME), Reply::withText('Zapsala jsem.')]);
    $model = TradesmanTurns::ask($scene, 'A ještě jedna.', [briefCall('01a1f000-0000-7000-8000-000000000000', 'Nic.', tool: UpdateJobBriefTool::NAME), Reply::withText('Nenašla jsem ji.')]);

    expect(briefAbout($scene))->toBe('Vinyl, 22 m² podle řemeslníka.')
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(UpdateJobBriefTool::UNKNOWN_JOB)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue();
});

it('zápis má každá strana vlastním nástrojem: zákazník update_enquiry_brief, řemeslník a Hlídač update_job_brief', function () {
    $names = fn (AssistantMode $mode) => array_map(fn (TurnTool $tool) => $tool->name(), app(TurnTools::class)->forMode($mode));

    expect($names(AssistantMode::Customer))->toContain(UpdateEnquiryBriefTool::NAME)->not->toContain(UpdateJobBriefTool::NAME)
        ->and($names(AssistantMode::Tradesman))->toContain(UpdateJobBriefTool::NAME)->not->toContain(UpdateEnquiryBriefTool::NAME)
        ->and($names(AssistantMode::Watcher))->toContain(UpdateJobBriefTool::NAME)->not->toContain(UpdateEnquiryBriefTool::NAME);
});
