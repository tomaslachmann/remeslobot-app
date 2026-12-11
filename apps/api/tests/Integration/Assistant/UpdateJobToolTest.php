<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\UpdateJob\UpdateJobTool;
use App\Domain\Geocoding\AddressCandidate;
use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobSite;
use App\Domain\Jobs\JobStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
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
