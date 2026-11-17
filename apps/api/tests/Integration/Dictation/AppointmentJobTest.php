<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Crystallization\Schemas\WindowSchemas;
use App\Domain\Dictation\Fills\Job\JobFill;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Dictation\DictationApi;
use Tests\Support\Dictation\DictationCorrections;
use Tests\Support\Dictation\DictationReplies;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Zakázka termínu z diktátu (#1163; rozhodnutí manažera v #269, orchestrátor: slot `job` vyplní
 * jen kód po domluvení, model ho nevidí). Jediná otevřená zakázka člověka se doplní, víc je otázka
 * s možnostmi a odpověď přes #1149, žádná je značka „nová zakázka podle `about`“. Model je fake.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    ['token' => $this->token, 'company' => $this->company] = CompanyDetailsApi::owner($this);
    $this->companyModel = Companies::find($this->company);
    $this->novak = People::create($this->companyModel, 'Jan Novák', '+420601123456');
});

/** @return array{kind: string, person_id: string, said: string} */
function jobWho(string $personId): array
{
    return ['kind' => 'person', 'person_id' => $personId, 'said' => 'Novák'];
}

/** @return array{kind: string, job_id: string, title: string, person_id: string} */
function jobValue(string $jobId, string $title, string $personId): array
{
    return ['kind' => 'job', 'job_id' => $jobId, 'title' => $title, 'person_id' => $personId];
}

/** @return array{kind: string, person_id: string|null} */
function newJob(?string $personId): array
{
    return ['kind' => 'new_job', 'person_id' => $personId];
}

/**
 * Zaměření 10. 3. 2027 v 8:00 (bez otázek #1147) u `$who`; `$second` doplní odpověď druhého okna. Vrátí odpověď konce.
 *
 * @param  array<string, mixed>|null  $who
 * @param  array<string, mixed>  $second
 * @return TestResponse<Response>
 */
function jobAppointment(object $test, ?array $who, array $second = []): TestResponse
{
    $changes = [
        ['slot' => 'kind', 'value' => ['kind' => 'appointment_kind', 'value' => 'survey']],
        ['slot' => 'time', 'value' => ['kind' => 'time', 'day' => '2027-03-10', 'time' => '08:00']],
        ...($second['changes'] ?? []),
    ];
    FakeModel::swap([DictationReplies::router('appointment', $who), DictationReplies::appointment([...$second, 'changes' => $changes]), DictationReplies::appointment()]);
    $id = DictationApi::started($test, $test->token, $test->company);
    DictationApi::window($test, $test->token, $test->company, $id, 1, ['zaměření u Nováka'])->assertOk();
    DictationApi::window($test, $test->token, $test->company, $id, 2, ['zaměření u Nováka', 'desátého března v osm'])->assertOk();

    return DictationApi::finish($test, $test->token, $test->company, $id)->assertOk();
}

/**
 * Zaměření u Nováka s časem; třetí okno navrhne `who` `$proposed` s nejasnou opravou `$slots` nad
 * „u Dvořáka“ (`who` po druhém okně ztuhne). Vrátí odpověď konce.
 *
 * @param  array<string, mixed>  $proposed
 * @param  list<string>  $slots
 * @return TestResponse<Response>
 */
function jobCorrected(object $test, array $proposed, array $slots): TestResponse
{
    $time = ['slot' => 'time', 'value' => ['kind' => 'time', 'day' => '2027-03-10', 'time' => '08:00']];
    FakeModel::swap([
        DictationReplies::router('appointment', jobWho($test->novak)),
        DictationReplies::appointment(['changes' => [DictationCorrections::SURVEY, $time]]),
        DictationReplies::appointment(['changes' => [['slot' => 'who', 'value' => $proposed]], 'corrections' => [DictationCorrections::at($slots)]]),
        DictationReplies::appointment(),
    ]);
    $id = DictationApi::started($test, $test->token, $test->company);
    $texts = ['zaměření u Nováka', 'koupelna', 'ne, u Dvořáka'];
    foreach ([1, 2, 3] as $seq) {
        DictationApi::window($test, $test->token, $test->company, $id, $seq, array_slice($texts, 0, $seq))->assertJsonPath('outcome', 'processed');
    }

    return DictationApi::finish($test, $test->token, $test->company, $id)->assertOk();
}

/**
 * @param  TestResponse<Response>  $state
 * @return array<string, mixed>|null
 */
function jobSlot(TestResponse $state): ?array
{
    return collect($state->json('slots'))->firstWhere('slot', 'job');
}

it('jediná otevřená zakázka člověka se doplní bez otázky; uzavřená se nepočítá', function () {
    $open = Jobs::create($this->companyModel, $this->novak, 'Koupelna Novák');
    $closed = Jobs::create($this->companyModel, $this->novak, 'Kuchyň Novák');
    DB::connection(Connections::OWNER)->table('jobs')->where('id', $closed)->update(['status' => 'completed']);

    $finished = jobAppointment($this, jobWho($this->novak));

    expect(jobSlot($finished))->toMatchArray(['state' => 'locked', 'value' => jobValue($open, 'Koupelna Novák', $this->novak), 'question' => null])
        ->and($finished->json('questions'))->toBe([]);
});

it('víc otevřených zakázek je otázka s možnostmi od nejstarší a novou zakázkou na konci; odpověď slot doplní', function (?int $chosen) {
    $first = Jobs::create($this->companyModel, $this->novak, 'Koupelna Novák');
    $second = Jobs::create($this->companyModel, $this->novak, 'Kuchyň Novák');
    $options = [jobValue($first, 'Koupelna Novák', $this->novak), jobValue($second, 'Kuchyň Novák', $this->novak), newJob($this->novak)];

    $finished = jobAppointment($this, jobWho($this->novak));

    expect($finished->json('questions'))->toEqual([[
        'slots' => ['job'], 'question' => JobFill::QUESTION, 'options' => $options, 'correction' => null,
    ]]);

    $answer = $options[$chosen ?? 2];
    $answered = DictationApi::answer($this, $this->token, $this->company, (string) $finished->json('id'), $finished->json('questions.0'), 'job', $answer)->assertOk();

    expect(jobSlot($answered))->toMatchArray(['state' => 'locked', 'value' => $answer])
        ->and($answered->json('questions'))->toBe([])
        ->and(Jobs::count($this->companyModel))->toBe(2);
})->with(['druhá zakázka' => 1, 'nová zakázka' => null]);

it('bez otevřené zakázky, i u nového člověka, nese blok značku nové zakázky a nic se nezaloží', function (bool $known) {
    $finished = jobAppointment($this, $known ? jobWho($this->novak) : DictationCorrections::NOVAK);

    expect(jobSlot($finished))->toMatchArray(['state' => 'locked', 'value' => newJob($known ? $this->novak : null)])
        ->and($finished->json('questions'))->toBe([])
        ->and(Jobs::count($this->companyModel))->toBe(0);
})->with(['člověk bez zakázky' => true, 'nový člověk' => false]);

it('nejasné komu nechá zakázku prázdnou; po odpovědi se zakázka doplní podle zvoleného člověka', function () {
    $job = Jobs::create($this->companyModel, $this->novak, 'Koupelna Novák');
    $dvorak = People::create($this->companyModel, 'Petr Dvořák', '+420602123456');
    $options = [jobWho($this->novak), ['kind' => 'person', 'person_id' => $dvorak, 'said' => 'Dvořák']];

    $finished = jobAppointment($this, null, ['questions' => [['slot' => 'who', 'question' => 'Novák, nebo Dvořák?', 'options' => $options]]]);

    expect(jobSlot($finished))->toBeNull()
        ->and(array_column($finished->json('questions'), 'slots'))->toBe([['who']]);

    $answered = DictationApi::answer($this, $this->token, $this->company, (string) $finished->json('id'), $finished->json('questions.0'), 'who', jobWho($this->novak))->assertOk();

    expect(jobSlot($answered))->toMatchArray(['state' => 'locked', 'value' => jobValue($job, 'Koupelna Novák', $this->novak)])
        ->and($answered->json('questions'))->toBe([]);
});

it('model zakázku nevidí ani nevyplní: schéma okna slot ani druhy hodnot nemá a jeho položka se zahodí', function () {
    $job = Jobs::create($this->companyModel, $this->novak, 'Koupelna Novák');
    $schemas = json_encode(app(WindowSchemas::class)->all(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    $finished = jobAppointment($this, jobWho($this->novak), ['changes' => [['slot' => 'job', 'value' => DictationReplies::about('koupelna')]]]);

    expect($schemas)->not->toContain('new_job')->not->toContain('job_id')
        ->and(DictationCorrections::discards($this->company, 'job'))->toBe(['unknown_slot'])
        ->and(jobSlot($finished))->toMatchArray(['state' => 'locked', 'value' => jobValue($job, 'Koupelna Novák', $this->novak)]);
});

it('nová zakázka patří člověku: po změně komu na člověka s víc zakázkami přijde otázka na zakázku (review #1169 S1)', function () {
    $dvorak = People::create($this->companyModel, 'Petr Dvořák', '+420602123456');
    $first = Jobs::create($this->companyModel, $dvorak, 'Koupelna Dvořák');
    $second = Jobs::create($this->companyModel, $dvorak, 'Kuchyň Dvořák');

    $finished = jobCorrected($this, ['kind' => 'person', 'person_id' => $dvorak, 'said' => 'Dvořák'], ['who', 'about']);

    expect(jobSlot($finished))->toMatchArray(['state' => 'locked', 'value' => newJob($this->novak)])
        ->and(array_column($finished->json('questions'), 'slots'))->toBe([['who', 'about']]);

    $answered = DictationApi::answer($this, $this->token, $this->company, (string) $finished->json('id'), $finished->json('questions.0'), 'who')->assertOk();

    expect(jobSlot($answered))->toMatchArray(['state' => 'unclear', 'value' => null])
        ->and($answered->json('questions'))->toEqual([[
            'slots' => ['job'], 'question' => JobFill::QUESTION, 'correction' => null,
            'options' => [jobValue($first, 'Koupelna Dvořák', $dvorak), jobValue($second, 'Kuchyň Dvořák', $dvorak), newJob($dvorak)],
        ]]);
});

it('otázka na nejasnou opravu nenabídne slot zakázky, ten model nevyplňuje (review #1169 L1)', function () {
    $finished = jobCorrected($this, DictationCorrections::DVORAK, ['who', 'job']);

    expect(array_column($finished->json('questions'), 'slots'))->toBe([['who']])
        ->and($finished->json('questions.0.options'))->toBe([]);
});

it('komu se změnou i otázkou je nejasné: zakázka zůstane prázdná a ptá se jen komu (mutace M06)', function () {
    Jobs::create($this->companyModel, $this->novak, 'Koupelna Novák');
    $dvorak = People::create($this->companyModel, 'Petr Dvořák', '+420602123456');
    $options = [jobWho($this->novak), ['kind' => 'person', 'person_id' => $dvorak, 'said' => 'Dvořák']];

    $finished = jobAppointment($this, null, [
        'changes' => [['slot' => 'who', 'value' => jobWho($this->novak)]],
        'questions' => [['slot' => 'who', 'question' => 'Novák, nebo Dvořák?', 'options' => $options]],
    ]);

    expect(DictationCorrections::who($finished))->toMatchArray(['state' => 'unclear', 'value' => jobWho($this->novak)])
        ->and(jobSlot($finished)['value'] ?? null)->toBeNull()
        ->and(array_column($finished->json('questions'), 'slots'))->toBe([['who']]);
});

it('oprava, která komu smaže, smaže i doplněnou zakázku (mutace M10)', function () {
    $job = Jobs::create($this->companyModel, $this->novak, 'Koupelna Novák');

    $finished = jobCorrected($this, ['kind' => 'clear'], ['who', 'about']);

    expect(jobSlot($finished))->toMatchArray(['state' => 'locked', 'value' => jobValue($job, 'Koupelna Novák', $this->novak)]);

    $answered = DictationApi::answer($this, $this->token, $this->company, (string) $finished->json('id'), $finished->json('questions.0'), 'who')->assertOk();

    expect(DictationCorrections::who($answered)['value'])->toBeNull()
        ->and(jobSlot($answered)['value'] ?? null)->toBeNull();
});
