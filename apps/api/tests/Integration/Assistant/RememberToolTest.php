<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Memories\Actions\RememberMemory;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;

/*
 * Nástroj `remember` (#872, návrh §4.1): Bára si v rozhovoru s řemeslníkem zapamatuje drobnost
 * k člověku, k zakázce, k řemeslníkovi, nebo bez vazby, s původem `said`. Kam věta patří a jestli
 * se týká zákazníka nebo peněz, říká model poli volání; kód jen směruje a text nečte. Model je
 * fake: že volí správný subjekt, měří eval a ověření se skutečným modelem.
 */

uses(CleanDatabase::class);

beforeEach(fn () => TradesmanTurns::install());

afterEach(fn () => Turns::repairInserts());

const KEYS = 'Klíče jsou pod rohožkou.';

/** Tah, ve kterém model zavolá `remember`; vrátí výsledek pro model. */
function rememberCall(Appointments $scene, array $input): array
{
    $input += ['kind' => 'fact', 'text' => KEYS, 'affects_customer_or_money' => false];
    $model = TradesmanTurns::ask($scene, 'U Svobody jsou klíče pod rohožkou.', [Reply::withToolCall(RememberTool::NAME, $input, id: 'call_remember'), Reply::withText('Dobře.')]);
    $result = array_last($model->prompts()[1]->messages)->content[0];

    return ['text' => $result->content, 'error' => $result->isError];
}

/**
 * Paměti firmy, jak jsou v databázi, od nejstarší.
 *
 * @return list<array<string, mixed>>
 */
function storedMemories(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('memories')->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all());
}

/** Svoboda se zakázkou ve firmě scény: `[person_id, job_id]`. */
function svoboda(Appointments $scene, string $phone = '+420602333444'): array
{
    $person = People::create($scene->company, 'Petr Svoboda', $phone);

    return [$person, Jobs::create($scene->company, $person, 'Koupelna Svoboda')];
}

it('„klíče jsou pod rohožkou“ u Svobody: paměť patří k zakázce Svobody, s původem', function () {
    $scene = Appointments::scene();
    [, $job] = svoboda($scene);

    $result = rememberCall($scene, ['subject' => 'job', 'name' => 'Petr Svoboda']);

    expect($result['error'])->toBeFalse()
        ->and($result['text'])->toStartWith(RememberTool::REMEMBERED)
        ->and(storedMemories($scene->company))->toHaveCount(1)
        ->and(storedMemories($scene->company)[0])->toMatchArray([
            'subject_type' => 'job', 'job_id' => $job, 'person_id' => null, 'user_id' => null,
            'kind' => 'fact', 'text' => KEYS, 'origin' => 'said', 'forgotten_at' => null,
        ]);
});

it('co se týká zákazníka nebo peněz, se neuloží a Bára se dozví, že si to zapsat neumí', function () {
    $scene = Appointments::scene();
    svoboda($scene);

    $result = rememberCall($scene, ['subject' => 'job', 'name' => 'Petr Svoboda', 'kind' => 'preference', 'text' => 'Svobodovi dávat slevu 10 %.', 'affects_customer_or_money' => true]);

    expect($result['error'])->toBeFalse()
        ->and($result['text'])->toStartWith(RememberTool::NOT_YET)
        ->and(Memories::count($scene->company))->toBe(0)
        ->and(Memories::inputs($scene->company, RememberMemory::class))->toBe([]);
});

it('směruje jen podle pole: stejný text bez dopadu na zákazníka a peníze se uloží', function () {
    $scene = Appointments::scene();
    svoboda($scene);

    rememberCall($scene, ['subject' => 'job', 'name' => 'Petr Svoboda', 'text' => 'Svobodovi dávat slevu 10 %.']);

    expect(array_column(storedMemories($scene->company), 'text'))->toBe(['Svobodovi dávat slevu 10 %.']);
});

it('paměť o člověku patří k člověku, ne k jeho zakázce', function () {
    $scene = Appointments::scene();
    [$person] = svoboda($scene);

    rememberCall($scene, ['subject' => 'person', 'name' => 'Petr Svoboda', 'text' => 'Zvonit dvakrát, mají psa.']);

    expect(storedMemories($scene->company)[0])->toMatchArray(['subject_type' => 'person', 'person_id' => $person, 'job_id' => null, 'user_id' => null]);
});

it('paměť o řemeslníkovi nese člena, se kterým Bára mluví, ať model pošle cokoli', function () {
    $scene = Appointments::scene();
    [$person] = svoboda($scene);

    rememberCall($scene, ['subject' => 'tradesman', 'person_id' => $person, 'kind' => 'preference', 'text' => 'Mezi 12 a 13 má klid.']);

    expect(storedMemories($scene->company)[0])->toMatchArray(['subject_type' => 'tradesman', 'user_id' => $scene->workerId, 'person_id' => null, 'job_id' => null, 'kind' => 'preference']);
});

it('paměť bez vazby žádné ID nenese', function () {
    $scene = Appointments::scene();

    rememberCall($scene, ['subject' => 'none', 'kind' => 'vocabulary', 'text' => 'Kolínko je přechodová lišta.']);

    expect(storedMemories($scene->company)[0])->toMatchArray(['subject_type' => 'none', 'person_id' => null, 'job_id' => null, 'user_id' => null, 'kind' => 'vocabulary']);
});

it('část jména nic neuloží a vrátí kandidáta; s person_id paměť patří k jeho zakázce', function () {
    $scene = Appointments::scene();
    [$person, $job] = svoboda($scene);

    $result = rememberCall($scene, ['subject' => 'job', 'name' => 'Svoboda']);

    expect(array_column(json_decode(explode("\n\n", $result['text'])[0], true)['body']['candidates'], 'person_id'))->toBe([$person])
        ->and($result['text'])->toContain('Nic se neuložilo')
        ->and(Memories::count($scene->company))->toBe(0);

    rememberCall($scene, ['subject' => 'job', 'name' => 'Svoboda', 'person_id' => $person]);

    expect(array_column(storedMemories($scene->company), 'job_id'))->toBe([$job]);
});

it('zákazník s víc otevřenými zakázkami: Bára je dostane na výběr a uloží až s job_id', function () {
    $scene = Appointments::scene();
    [$person, $bathroom] = svoboda($scene);
    $kitchen = Jobs::create($scene->company, $person, 'Kuchyň Svoboda');

    $result = rememberCall($scene, ['subject' => 'job', 'name' => 'Petr Svoboda']);

    expect(array_column(json_decode(explode("\n\n", $result['text'])[0], true)['body']['jobs'], 'id'))->toBe([$bathroom, $kitchen])
        ->and($result['text'])->toContain('Nic se neuložilo')
        ->and(Memories::count($scene->company))->toBe(0);

    rememberCall($scene, ['subject' => 'job', 'name' => 'Petr Svoboda', 'job_id' => $kitchen]);

    expect(array_column(storedMemories($scene->company), 'job_id'))->toBe([$kitchen]);
});

it('zakázka, která mezi otevřenými zakázkami člověka není, nic neuloží', function (Closure $jobId) {
    $scene = Appointments::scene();
    svoboda($scene);

    $result = rememberCall($scene, ['subject' => 'job', 'name' => 'Petr Svoboda', 'job_id' => $jobId($scene)]);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toContain('Nic se neuložilo')
        ->and(Memories::count($scene->company))->toBe(0);
})->with([
    'zakázka jiného zákazníka' => [fn (Appointments $scene) => $scene->jobId],
    'zakázka jiné firmy' => [function () {
        $other = Companies::create('Cizí firma');

        return Jobs::create($other, People::create($other, 'Petr Svoboda', '+420602333444'));
    }],
    'není to ID' => [fn () => 'koupelna'],
]);

it('člověk bez otevřené zakázky: paměť k zakázce nevznikne', function () {
    $scene = Appointments::scene();
    People::create($scene->company, 'Petr Svoboda', '+420602333444');

    $result = rememberCall($scene, ['subject' => 'job', 'name' => 'Petr Svoboda']);

    expect($result['text'])->toContain('nemá otevřenou zakázku')
        ->and(Memories::count($scene->company))->toBe(0);
});

it('neznámý člověk ani člověk jiné firmy paměť nedostane', function (Closure $input) {
    $scene = Appointments::scene();
    $other = Companies::create('Cizí firma');
    $foreign = People::create($other, 'Petr Svoboda', '+420602333444');

    $result = rememberCall($scene, ['subject' => 'person', ...$input($foreign)]);

    expect($result['text'])->toContain('Nikoho takového')
        ->and(Memories::count($scene->company))->toBe(0)
        ->and(Memories::count($other))->toBe(0);
})->with([
    'jméno' => [fn () => ['name' => 'Petr Svoboda']],
    'cizí ID' => [fn (string $foreign) => ['name' => 'Petr Svoboda', 'person_id' => $foreign]],
    'bez jména' => [fn () => []],
]);

it('obnovený tah po zapomenutí vrátí původní výsledek a nic nezapíše znovu', function () {
    $scene = Appointments::scene();
    svoboda($scene);
    $model = FakeModel::swap([Reply::withToolCall(RememberTool::NAME, ['subject' => 'job', 'name' => 'Petr Svoboda', 'kind' => 'fact', 'text' => KEYS, 'affects_customer_or_money' => false], id: 'call_remember'), Reply::withText('Dobře.')]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');
    Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => 'U Svobody jsou klíče pod rohožkou.']);

    expect(fn () => TradesmanTurns::run($scene))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    // Řemeslník paměť mezitím nechal zapomenout: vstup příkazu zápisu je vyprázdněný.
    Memories::forget($scene->company, storedMemories($scene->company)[0]['id']);
    TradesmanTurns::run($scene);

    $stored = storedMemories($scene->company);
    expect(array_last($model->prompts()[1]->messages)->content[0]->content)->toStartWith(RememberTool::REMEMBERED)
        ->and($stored)->toHaveCount(1)
        ->and($stored[0]['text'])->toBeNull()
        ->and($stored[0]['forgotten_at'])->not->toBeNull()
        ->and(Memories::inputs($scene->company, RememberMemory::class))->toHaveCount(1);
});
