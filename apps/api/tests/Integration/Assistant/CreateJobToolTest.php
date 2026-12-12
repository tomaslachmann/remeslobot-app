<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\CreateJob\CreateJobTool;
use App\Domain\Assistant\Tools\EnquiryBrief\EnquiryBriefWrite;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Geocoding\AddressCandidate;
use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobSite;
use App\Domain\Jobs\JobSources;
use App\Domain\Jobs\JobStatus;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;

/*
 * Zakázka z věty řemeslníka `create_job` (#1573, story #55 UC-2): Bára najde člověka, založí zakázku se zápisem
 * a adresou rovnou, bez karty, a zákazníkovi nic nepošle. Otevřená zakázka téhož člověka bez `separate_job` nic
 * nezaloží (pravidlo #1188), stará rozdělaná zakázka vznikne i v jiném stavu. Model i geocoding jsou falešné;
 * tabulka chování z ticketu je tu řádek po řádku.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    $this->scene = Appointments::scene();
    $this->novak = People::create($this->scene->company, 'Jan Novák', '+420602111222');
});

afterEach(fn () => Turns::repairInserts());

/** Člověk, který ve firmě není; test ho posílá schválně. */
const CREATE_JOB_NOBODY = '01a1f000-0000-7000-8000-0000000000a1';

/** @param  array<string, mixed>  $input */
function createJobCall(string $personId, array $input = [], string $id = 'call_create_job'): Reply
{
    return Reply::withToolCall(CreateJobTool::NAME, [
        'person_id' => $personId, 'title' => 'Koupelna', 'about' => 'Rekonstrukce koupelny.', 'open' => 'Rozměry neznámé.', 'separate_job' => false, ...$input,
    ], id: $id);
}

/** @return list<Job> zakázky člověka `$personId`, od nejstarší */
function createJobJobs(Appointments $scene, string $personId): array
{
    return CompanyContext::run($scene->company->id, fn () => Job::query()->where('customer_person_id', $personId)->orderBy('created_at')->orderBy('id')->get()->all());
}

function createJobBrief(Appointments $scene, string $jobId): ?EnquiryBrief
{
    return CompanyContext::run($scene->company->id, fn () => EnquiryBrief::ofJob($jobId, BriefSide::Company));
}

it('„Novák volal, koupelna, Lipová 12“: najde Nováka a založí poptávku s neověřenou adresou, nabídkou z mapy a zápisem', function () {
    $scene = $this->scene;
    app(FakeGeocoding::class)->offer('Lipová 12, Praha', new AddressCandidate('place-lipova', 'Lipová 12, 120 00 Praha, Česko'));

    $model = TradesmanTurns::ask($scene, 'Novák volal, chce koupelnu, Lipová 12 v Praze.', [
        Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people']], id: 'call_search'),
        createJobCall($this->novak, ['address' => ' Lipová 12, Praha ']),
        Reply::withText('Založila jsem Novákovi koupelnu na Lipové 12.'),
    ]);
    [$job] = createJobJobs($scene, $this->novak);
    $result = ReplyTurns::results($model)[1];

    expect($result[1])->toBeFalse()
        ->and($result[0])->toBe(sprintf(CreateJobTool::CREATED, $job->id, 'enquiry').' '.CreateJobTool::ADDRESS_SAVED.' '.sprintf('Zápis poptávky (job_id %s) je přepsaný. Je to podklad pro řemeslníka a další tahy, ne opora pro cenu, čas ani slib.', $job->id))
        ->and($job->title)->toBe('Koupelna')
        ->and($job->status)->toBe(JobStatus::Enquiry)
        ->and($job->source_channel)->toBe(JobSources::MANUAL)
        ->and($job->site())->toEqual(new JobSite('Lipová 12, Praha'))
        ->and($job->offeredPlaceIds())->toBe(['place-lipova'])
        ->and(createJobBrief($scene, $job->id)?->only(['about', 'open']))->toBe(['about' => 'Rekonstrukce koupelny.', 'open' => 'Rozměry neznámé.'])
        ->and(TradesmanTurns::outbound($scene->company))->toBe(0);
});

it('věcný popis zakázky Bára zapíše se side customer do části pro zákazníka, zápis firmy zůstane prázdný (#1580)', function () {
    $scene = $this->scene;

    TradesmanTurns::ask($scene, 'Novák volal, chce koupelnu.', [
        Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people']], id: 'call_search'),
        createJobCall($this->novak, ['side' => 'customer']),
        Reply::withText('Založila jsem.'),
    ]);
    [$job] = createJobJobs($scene, $this->novak);

    expect(CompanyContext::run($scene->company->id, fn () => EnquiryBrief::ofJob($job->id, BriefSide::Customer))?->only(['about', 'open']))->toBe(['about' => 'Rekonstrukce koupelny.', 'open' => 'Rozměry neznámé.'])
        ->and(createJobBrief($scene, $job->id))->toBeNull();
});

it('Novák s otevřenou zakázkou bez separate_job: nic nového nevznikne a model dostane existující; se separate_job vznikne druhá', function () {
    $scene = $this->scene;
    BlindFake::knows($scene->customerId, 'zákazník scény z přípravy testu; Bára ho má z hledání, test ten krok vynechává');

    $same = TradesmanTurns::ask($scene, 'Horáková chce ještě tu podlahu.', [createJobCall($scene->customerId), Reply::withText('Tu už má.')]);
    $after = createJobJobs($scene, $scene->customerId);
    $other = TradesmanTurns::ask($scene, 'Ne, k tomu ještě koupelnu, to je jiná práce.', [createJobCall($scene->customerId, ['separate_job' => true]), Reply::withText('Založila jsem.')]);

    expect(ReplyTurns::results($same)[0])->toEqual([sprintf(CreateJobTool::EXISTING, json_encode([[
        'id' => $scene->jobId, 'title' => $after[0]->title, 'status' => 'enquiry', 'has_address' => false,
    ]], JSON_UNESCAPED_UNICODE)), false])
        ->and(array_map(fn (Job $job) => $job->id, $after))->toBe([$scene->jobId])
        ->and(ReplyTurns::results($other)[0][1])->toBeFalse()
        ->and(createJobJobs($scene, $scene->customerId))->toHaveCount(2);
});

it('„kuchyň u Horákové, domluvené“: stará rozdělaná zakázka vznikne rovnou ve stavu domluveno; bez adresy nic neukládá', function () {
    $scene = $this->scene;
    $horakova = People::create($scene->company, 'Eva Horáková', '+420604555666');
    BlindFake::knows($horakova, 'člověk z přípravy testu; Bára ho má z hledání, test ten krok vynechává');

    $model = TradesmanTurns::ask($scene, 'Mám rozdělanou kuchyň u Horákové, domluvené.', [
        createJobCall($horakova, ['title' => 'Kuchyň', 'about' => 'Kuchyňská linka.', 'open' => '', 'status' => 'agreed', 'address' => null]),
        Reply::withText('Převedla jsem.'),
    ]);
    [$job] = createJobJobs($scene, $horakova);

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(CreateJobTool::CREATED, $job->id, 'agreed').' '.sprintf(EnquiryBriefWrite::WRITTEN, $job->id), false])
        ->and($job->status)->toBe(JobStatus::Agreed)
        ->and(createJobBrief($scene, $job->id)?->only(['about', 'open']))->toBe(['about' => 'Kuchyňská linka.', 'open' => ''])
        ->and($job->site())->toBeNull()
        ->and(app(FakeGeocoding::class)->queries())->toBe([]);
});

it('člověk, který ve firmě není, ani koncový stav nic nezaloží a model dostane důvod', function () {
    $scene = $this->scene;
    BlindFake::knows(CREATE_JOB_NOBODY, 'schválně člověk, který není: test hlídá odmítnutí');
    BlindFake::knows($this->novak, 'člověk z přípravy testu; test hlídá jen odmítnutí stavu');

    $model = TradesmanTurns::ask($scene, 'Novák volal, chce koupelnu.', [
        createJobCall(CREATE_JOB_NOBODY, id: 'call_nobody'),
        createJobCall($this->novak, ['status' => 'completed'], 'call_completed'),
        Reply::withText('Nikoho takového nemáš.'),
    ]);

    $results = ReplyTurns::results($model);

    expect($results[0])->toBe([CreateJobTool::NO_PERSON, true])
        // Koncový stav není ve výčtu schématu, odmítne ho brána.
        ->and($results[1][1])->toBeTrue()
        ->and(createJobJobs($scene, $this->novak))->toBe([]);
});

it('člověk z jiné firmy: nic se nezaloží a model dostane NO_PERSON', function () {
    $scene = $this->scene;
    $stranger = People::create(Companies::create('Novák instalace'), 'Jan Cizí', '+420605777888');
    BlindFake::knows($stranger, 'schválně člověk jiné firmy: test hlídá hranici firmy');

    $model = TradesmanTurns::ask($scene, 'Cizí volal, chce koupelnu.', [createJobCall($stranger), Reply::withText('Nikoho takového nemáš.')]);

    expect(ReplyTurns::results($model))->toBe([[CreateJobTool::NO_PERSON, true]])
        ->and(createJobJobs($scene, $stranger))->toBe([]);
});

it('zápis, který akce odmítne: zakázka zůstane, výsledek řekne, že se zápis neuložil, a další volání vrátí existující', function () {
    $scene = $this->scene;
    BlindFake::knows($this->novak, 'člověk z přípravy testu; Bára ho má z hledání, test ten krok vynechává');

    $model = TradesmanTurns::ask($scene, 'Novák volal, chce koupelnu.', [
        createJobCall($this->novak, ['about' => '   '], 'call_blank_brief'),
        createJobCall($this->novak, [], 'call_again'),
        Reply::withText('Založila jsem.'),
    ]);
    $jobs = createJobJobs($scene, $this->novak);
    [$first, $again] = ReplyTurns::results($model);

    expect($jobs)->toHaveCount(1)
        ->and($first[1])->toBeFalse()
        ->and($first[0])->toStartWith(sprintf(CreateJobTool::CREATED, $jobs[0]->id, 'enquiry'))->toContain('Zápis se neuložil:')
        ->and(createJobBrief($scene, $jobs[0]->id))->toBeNull()
        ->and($again[0])->toStartWith('Nic se nezaložilo: zákazník už má otevřenou zakázku:')->toContain($jobs[0]->id);
});

it('geocoding selže: adresa se uloží neověřená bez nabídky a zakázka vznikne', function () {
    $scene = $this->scene;
    app(FakeGeocoding::class)->unavailable();
    BlindFake::knows($this->novak, 'člověk z přípravy testu; Bára ho má z hledání, test ten krok vynechává');

    $model = TradesmanTurns::ask($scene, 'Novák, koupelna, Lipová 12.', [createJobCall($this->novak, ['address' => 'Lipová 12']), Reply::withText('Založila jsem.')]);
    [$job] = createJobJobs($scene, $this->novak);

    expect(ReplyTurns::results($model)[0][0])->toContain(CreateJobTool::ADDRESS_SAVED)
        ->and($job->site())->toEqual(new JobSite('Lipová 12'))
        ->and($job->offeredPlaceIds())->toBe([]);
});

it('adresa, kterou akce odmítne: zakázka zůstane a výsledek řekne, že se adresa neuložila', function () {
    $scene = $this->scene;
    $turn = new AssistantTurn((string) Str::uuid7(), $scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $run = new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($scene->company->id, $scene->workerId));
    // Volání přímo, mimo bránu: schéma by delší adresu odmítlo dřív, test hlídá, jak nástroj ohlásí odmítnutí akce.
    $call = createJobCall($this->novak, ['address' => str_repeat('a', SetJobSite::MAX_ADDRESS_LENGTH + 1)])->content[0];
    assert($call instanceof ToolCall);

    $outcome = app(CreateJobTool::class)->run($call, $run);
    [$job] = createJobJobs($scene, $this->novak);

    expect($outcome->isError)->toBeFalse()
        ->and($outcome->text)->toStartWith(sprintf(CreateJobTool::CREATED, $job->id, 'enquiry'))
        ->toContain('Adresa se neuložila:')
        ->not->toContain(CreateJobTool::ADDRESS_SAVED)
        ->and($job->site())->toBeNull();
});

it('obnovené volání pod stejným klíčem zakázku přehraje, místo aby ji našlo jako otevřenou', function () {
    $scene = $this->scene;
    $turn = new AssistantTurn((string) Str::uuid7(), $scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $run = new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($scene->company->id, $scene->workerId));
    $call = createJobCall($this->novak, ['address' => 'Lipová 12'])->content[0];
    assert($call instanceof ToolCall);

    $first = app(CreateJobTool::class)->run($call, $run);
    $again = app(CreateJobTool::class)->run($call, $run);
    $jobs = createJobJobs($scene, $this->novak);

    expect($again->text)->toBe($first->text)
        ->and($again->isError)->toBeFalse()
        ->and($jobs)->toHaveCount(1)
        ->and($jobs[0]->site())->toEqual(new JobSite('Lipová 12'));
});
