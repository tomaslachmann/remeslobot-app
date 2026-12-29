<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\UpdateJob\UpdateJobTool;
use App\Domain\Geocoding\AddressCandidate;
use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\Actions\RenameJob;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobSite;
use App\Domain\Jobs\JobStatus;
use App\Domain\People\Person;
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
use Tests\Support\Jobs;

/*
 * Oprava zakázky z věty řemeslníka `update_job` (#1575, story #55 UC-3): adresa přes `SetJobSite` s geocodingem jako
 * u `create_job`, název přes `RenameJob`, uzavřená zakázka se neopraví. Tabulka chování z ticketu je tu řádek po řádku.
 * Model i geocoding jsou falešné.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    $this->scene = Appointments::scene();
    BlindFake::knows($this->scene->jobId, 'zakázka scény z přípravy testu; Bára ji má z hledání, test ten krok vynechává');
});

afterEach(fn () => Turns::repairInserts());

/** @param  array<string, mixed>  $input */
function updateJobCall(string $jobId, array $input = [], string $id = 'call_update_job'): Reply
{
    return Reply::withToolCall(UpdateJobTool::NAME, ['job_id' => $jobId, 'title' => null, 'address' => null, 'place_id' => null, ...$input], id: $id);
}

function updateJobLoad(Appointments $scene): Job
{
    return CompanyContext::run($scene->company->id, fn () => Job::query()->findOrFail($scene->jobId));
}

it('„adresa je Lipová 14“: uloží neověřenou adresu s nabídkou z mapy a „to je ono“ ji potvrdí', function () {
    $scene = $this->scene;
    app(FakeGeocoding::class)->offer('Lipová 14, Praha', new AddressCandidate('place-lipova-14', 'Lipová 14, 120 00 Praha, Česko'));

    $model = TradesmanTurns::ask($scene, 'Adresa je Lipová 14 v Praze.', [updateJobCall($scene->jobId, ['address' => ' Lipová 14, Praha ']), Reply::withText('Uložila jsem.')]);
    $saved = updateJobLoad($scene);
    $first = ReplyTurns::results($model)[0];

    expect($first[1])->toBeFalse()
        ->and($first[0])->toContain("job_id {$scene->jobId}")->toContain('zatím neověřená')->toContain('place_id place-lipova-14')
        ->and($saved->site())->toEqual(new JobSite('Lipová 14, Praha'))
        ->and($saved->offeredPlaceIds())->toBe(['place-lipova-14']);

    $confirm = TradesmanTurns::ask($scene, 'Jo, to je ono.', [updateJobCall($scene->jobId, ['place_id' => 'place-lipova-14'], 'call_confirm'), Reply::withText('Ověřeno.')]);

    expect(ReplyTurns::results($confirm)[0])->toBe([sprintf(UpdateJobTool::VERIFIED, $scene->jobId), false])
        ->and(updateJobLoad($scene)->site()?->verified())->toBeTrue()
        ->and(TradesmanTurns::outbound($scene->company))->toBe(0);
});

it('geocoding selže: adresa se uloží neověřená bez nabídky', function () {
    $scene = $this->scene;
    app(FakeGeocoding::class)->unavailable();

    $model = TradesmanTurns::ask($scene, 'Adresa je Lipová 14.', [updateJobCall($scene->jobId, ['address' => 'Lipová 14']), Reply::withText('Uložila jsem.')]);

    expect(ReplyTurns::results($model)[0][0])->toContain('ověřit ji teď nejde')
        ->and(updateJobLoad($scene)->site())->toEqual(new JobSite('Lipová 14'))
        ->and(updateJobLoad($scene)->offeredPlaceIds())->toBe([]);
});

it('místo, které nikdo nenabídl, se nepotvrdí', function () {
    $scene = $this->scene;
    app(FakeGeocoding::class)->offer('Lipová 14', new AddressCandidate('place-a', 'Lipová 14, Praha'));
    $model = TradesmanTurns::ask($scene, 'Lipová 14.', [
        updateJobCall($scene->jobId, ['address' => 'Lipová 14']),
        updateJobCall($scene->jobId, ['place_id' => 'place-vymyslene'], 'call_foreign'),
        Reply::withText('Neověřila jsem.'),
    ]);
    $second = ReplyTurns::results($model)[1];

    expect($second[1])->toBeTrue()
        ->and($second[0])->toContain('Adresa se neověřila')->toContain(UpdateJobTool::CONFIRM_ONLY_OFFERED)
        ->and(updateJobLoad($scene)->site()?->verified())->toBeFalse();
});

it('„přejmenuj na koupelna a chodba“: nový název a nic neodchází; stejný název nic nemění', function () {
    $scene = $this->scene;
    $before = updateJobLoad($scene);

    $model = TradesmanTurns::ask($scene, 'Přejmenuj to na koupelna a chodba.', [
        updateJobCall($scene->jobId, ['title' => ' koupelna a chodba ']),
        updateJobCall($scene->jobId, ['title' => 'koupelna a chodba'], 'call_same'),
        Reply::withText('Přejmenovala jsem.'),
    ]);
    [$renamed, $same] = ReplyTurns::results($model);
    $after = updateJobLoad($scene);

    expect($renamed)->toBe([sprintf(UpdateJobTool::RENAMED, $scene->jobId, 'koupelna a chodba'), false])
        ->and($same)->toBe([sprintf(UpdateJobTool::SAME_TITLE, $scene->jobId, 'koupelna a chodba'), false])
        ->and($after->title)->toBe('koupelna a chodba')
        ->and($after->version)->toBe($before->version + 1)
        ->and(TradesmanTurns::outbound($scene->company))->toBe(0);
});

it('název i adresa v jednom volání: změní se obojí', function () {
    $scene = $this->scene;
    app(FakeGeocoding::class)->offer('Lipová 14', new AddressCandidate('place-a', 'Lipová 14, Praha'));

    $model = TradesmanTurns::ask($scene, 'Koupelna, Lipová 14.', [updateJobCall($scene->jobId, ['title' => 'Koupelna', 'address' => 'Lipová 14']), Reply::withText('Hotovo.')]);
    $text = ReplyTurns::results($model)[0][0];

    expect($text)->toStartWith(sprintf(UpdateJobTool::RENAMED, $scene->jobId, 'Koupelna'))->toContain('place_id place-a')
        ->and(updateJobLoad($scene)->title)->toBe('Koupelna')
        ->and(updateJobLoad($scene)->site())->toEqual(new JobSite('Lipová 14'));
});

it('uzavřená zakázka: nic se nezmění a model dostane důvod', function () {
    $scene = $this->scene;
    Jobs::run($scene->company, new AdvanceJobStatus($scene->jobId, JobStatus::Lost, CloseReason::Other));
    $before = updateJobLoad($scene);

    $model = TradesmanTurns::ask($scene, 'Změň adresu a název.', [
        updateJobCall($scene->jobId, ['title' => 'Jiný název'], 'call_title'),
        updateJobCall($scene->jobId, ['address' => 'Lipová 14'], 'call_address'),
        Reply::withText('Uzavřenou zakázku neopravím.'),
    ]);
    [$title, $address] = ReplyTurns::results($model);
    $after = updateJobLoad($scene);

    expect($title[1])->toBeTrue()->and($title[0])->toContain('Uzavřená zakázka')
        ->and($address[1])->toBeTrue()->and($address[0])->toContain('Uzavřená zakázka')
        ->and($after->title)->toBe($before->title)
        ->and($after->site())->toBeNull();
});

it('prázdné volání, obojí adresa a neznámá zakázka nic nezmění', function () {
    $scene = $this->scene;
    $stranger = '01a1f000-0000-7000-8000-0000000000b1';
    BlindFake::knows($stranger, 'schválně zakázka, která není: test hlídá odmítnutí');
    $before = updateJobLoad($scene);

    $model = TradesmanTurns::ask($scene, 'Něco uprav.', [
        updateJobCall($scene->jobId, [], 'call_nothing'),
        updateJobCall($scene->jobId, ['address' => 'Lipová 14', 'place_id' => 'place-a'], 'call_both'),
        updateJobCall($stranger, ['title' => 'Cizí'], 'call_unknown'),
        Reply::withText('Nic.'),
    ]);

    expect(ReplyTurns::results($model))->toBe([[UpdateJobTool::NOTHING, true], [UpdateJobTool::ONE_ADDRESS, true], [UpdateJobTool::UNKNOWN_JOB, true]])
        ->and(updateJobLoad($scene)->version)->toBe($before->version);
});

it('název přes 255 znaků a název jen z mezer nic nezmění', function () {
    $scene = $this->scene;
    $before = updateJobLoad($scene);

    $model = TradesmanTurns::ask($scene, 'Přejmenuj.', [
        updateJobCall($scene->jobId, ['title' => str_repeat('a', 256)], 'call_long'),
        updateJobCall($scene->jobId, ['title' => '   '], 'call_blank'),
        Reply::withText('Nic.'),
    ]);
    [$long, $blank] = ReplyTurns::results($model);

    // Přes 255 znaků zastaví už schéma nástroje, ještě před akcí.
    expect($long[1])->toBeTrue()->and($long[0])->toContain('Maximum string length is 255')
        ->and($blank)->toBe([UpdateJobTool::NOTHING, true])
        ->and(updateJobLoad($scene)->version)->toBe($before->version);
});

it('zakázka jiné firmy se neopraví', function () {
    $scene = $this->scene;
    $other = Appointments::scene(phone: '602999888');
    BlindFake::knows($other->jobId, 'zakázka cizí firmy: test hlídá, že ji nástroj nevidí');
    $before = Jobs::load($other->company, $other->jobId);

    $model = TradesmanTurns::ask($scene, 'Uprav cizí.', [updateJobCall($other->jobId, ['title' => 'Cizí', 'address' => 'Lipová 14']), Reply::withText('Nic.')]);

    expect(ReplyTurns::results($model)[0])->toBe([UpdateJobTool::UNKNOWN_JOB, true])
        ->and(Jobs::load($other->company, $other->jobId)->title)->toBe($before->title);
});

it('uzavřená zakázka: potvrzení místa i název s adresou v jednom volání se odmítnou a nic se nezmění', function () {
    $scene = $this->scene;
    app(FakeGeocoding::class)->offer('Lipová 14', new AddressCandidate('place-a', 'Lipová 14, Praha'));
    Jobs::run($scene->company, new AdvanceJobStatus($scene->jobId, JobStatus::Lost, CloseReason::Other));
    $before = updateJobLoad($scene);

    $model = TradesmanTurns::ask($scene, 'Uprav.', [
        updateJobCall($scene->jobId, ['place_id' => 'place-a'], 'call_place'),
        updateJobCall($scene->jobId, ['title' => 'Jiný', 'address' => 'Lipová 14'], 'call_both'),
        Reply::withText('Nic.'),
    ]);
    [$place, $both] = ReplyTurns::results($model);

    expect($place[1])->toBeTrue()->and($place[0])->toContain('Uzavřená zakázka')
        ->and($both[1])->toBeTrue()->and($both[0])->toContain('Uzavřená zakázka')
        ->and(updateJobLoad($scene)->title)->toBe($before->title)
        ->and(updateJobLoad($scene)->site())->toBeNull();
});

it('název přejde a potvrzení nenabídnutého místa selže: název zůstane a model dostane radu', function () {
    $scene = $this->scene;

    $model = TradesmanTurns::ask($scene, 'Koupelna.', [updateJobCall($scene->jobId, ['title' => 'Koupelna', 'place_id' => 'place-vymyslene']), Reply::withText('Hotovo.')]);
    [$text, $isError] = ReplyTurns::results($model)[0];

    expect($isError)->toBeFalse()
        ->and($text)->toStartWith('Název je změněný, adresa ne: ')->toContain(UpdateJobTool::CONFIRM_ONLY_OFFERED)
        ->and(updateJobLoad($scene)->title)->toBe('Koupelna');
});

it('název jen z mezer s adresou: adresa se uloží a výsledek řekne, že se název nezměnil', function () {
    $scene = $this->scene;
    $before = updateJobLoad($scene);

    $model = TradesmanTurns::ask($scene, 'Adresa Lipová 14.', [updateJobCall($scene->jobId, ['title' => '  ', 'address' => 'Lipová 14']), Reply::withText('Uloženo.')]);
    $text = ReplyTurns::results($model)[0][0];

    expect($text)->toContain(UpdateJobTool::BLANK_TITLE)->toContain('Adresa zakázky')
        ->and(updateJobLoad($scene)->title)->toBe($before->title)
        ->and(updateJobLoad($scene)->site())->toEqual(new JobSite('Lipová 14'));
});

/** Volání nástroje přímo v tahu řemeslníka scény: stejné `$step` je stejný klíč, tedy obnovený tah. */
function updateJobRun(Appointments $scene, array $input, int $step = 1): ToolOutcome
{
    $turn = new AssistantTurn('01a20000-0000-7000-8000-000000000001', $scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $call = new ToolCall('call_update_job', UpdateJobTool::NAME, (string) json_encode(['job_id' => $scene->jobId, 'title' => null, 'address' => null, 'place_id' => null, ...$input]));

    return app(UpdateJobTool::class)->run($call, new ToolRun($turn, TurnKey::call($turn->id, $step, 0), Actor::assistantFor($scene->company->id, $scene->workerId)));
}

it('obnovený tah: přejmenování se přehraje jako přejmenování, bez druhé změny verze', function () {
    $scene = $this->scene;
    BlindFake::knows($scene->jobId, 'přímé volání nástroje bez vyhledání');
    $before = updateJobLoad($scene);

    $first = updateJobRun($scene, ['title' => 'Koupelna']);
    $replayed = updateJobRun($scene, ['title' => 'Koupelna']);

    expect($replayed->text)->toBe($first->text)->toBe(sprintf(UpdateJobTool::RENAMED, $scene->jobId, 'Koupelna'))
        ->and($replayed->actionInvocationId)->toBe($first->actionInvocationId)
        ->and(updateJobLoad($scene)->version)->toBe($before->version + 1);
});

it('obnovený tah: přejmenování, které původně nic nezměnilo, se přehraje jako „už se tak jmenuje“ bez záznamu příkazu', function () {
    $scene = $this->scene;
    BlindFake::knows($scene->jobId, 'přímé volání nástroje bez vyhledání');
    $before = updateJobLoad($scene);

    $first = updateJobRun($scene, ['title' => $before->title], 2);
    $replayed = updateJobRun($scene, ['title' => $before->title], 2);

    expect($first->text)->toBe(sprintf(UpdateJobTool::SAME_TITLE, $scene->jobId, $before->title))
        ->and($replayed->text)->toBe($first->text)
        ->and($replayed->actionInvocationId)->toBeNull()
        ->and(updateJobLoad($scene)->version)->toBe($before->version);
});

it('třída rizika: samotný název je přejmenování, adresa nebo potvrzení místa přidá uložení místa; obojí je volné', function () {
    $scene = $this->scene;
    $tool = app(UpdateJobTool::class);
    $call = fn (array $input) => new ToolCall('call_risk', UpdateJobTool::NAME, (string) json_encode(['job_id' => $scene->jobId, 'title' => null, 'address' => null, 'place_id' => null, ...$input]));
    $decide = fn (string $type): string => app(RiskPolicy::class)->decideFor(Actor::assistant($scene->company->id), $type, [new Target(Person::ref($scene->customerId), Relation::Subject)])->verdict->value;
    $types = fn (array $input): array => [$tool->riskType(), ...$tool->callRiskTypes($call($input))];

    expect($types(['title' => 'Nový']))->toBe([RenameJob::class])
        ->and($types(['title' => 'Nový', 'address' => 'Lipová 14']))->toBe([RenameJob::class, SetJobSite::class])
        ->and($types(['place_id' => 'place-a']))->toBe([RenameJob::class, SetJobSite::class])
        ->and(array_map($decide, $types(['place_id' => 'place-a'])))->toBe(array_map($decide, [RenameJob::class, SetJobSite::class]));
});
