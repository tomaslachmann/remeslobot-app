<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Thinking;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Names\PersonNameAsk;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;

/*
 * Pády jména účtu na pozadí (#1060, zakladatel 14. 11. 2026: „Navrhne model, opraví v Nastavení“):
 * stejný vzor jako rod účtu. Přijaté členství pošle job z konzumenta logu, job se zeptá modelu
 * přes port za firmu a zapíše tvary. Účet bez jména nebo s tvary model nevolá, odpověď mimo tvar
 * ani selhání modelu nic nezapíšou. Konzument vidí jen commitnuté události, proto čistá databáze.
 */

uses(CleanDatabase::class);

function accountForms(array $override = []): array
{
    return ['short_name' => 'Horáková', 'initial' => 'H', 'genitive' => 'Horákové', 'dative' => 'Horákové', 'accusative' => 'Horákovou', 'instrumental' => 'Horákovou', ...$override];
}

function formsAnswer(array $override = []): Reply
{
    return Reply::withText(json_encode([...accountForms($override), 'gender' => 'male'], JSON_THROW_ON_ERROR));
}

/** @return array<string, mixed> */
function storedAccountForms(string $userId): array
{
    return (array) DB::connection('pgsql_owner')->table('users')->where('id', $userId)->first(['short_name', 'initial', 'name_forms']);
}

it('vstup do firmy pošle job do fronty assistant za tu firmu', function () {
    $a = Companies::create('Hájek instalatérství');
    Queue::fake();
    app(EventConsumers::class)->run();

    $jana = Companies::user(['name' => 'Jana Horáková']);
    Companies::addMember($a, $jana);
    app(EventConsumers::class)->run();

    Queue::assertPushedOn('assistant', FillAccountNameForms::class, fn (FillAccountNameForms $job) => [$job->companyId, $job->userId] === [$a->id, $jana->id]);
    Queue::assertPushed(FillAccountNameForms::class, 1);
});

it('job se zeptá modelu na jméno jako osobu, se schématem pádů, a zapíše tvary', function () {
    $a = Companies::create('Hájek instalatérství');
    $jana = Companies::user(['name' => 'Jana Horáková']);
    Companies::addMember($a, $jana);
    $model = FakeModel::swap([formsAnswer()]);

    dispatch_sync(new FillAccountNameForms($a->id, $jana->id));

    /** @var Prompt $prompt */
    $prompt = $model->prompts()[0];
    $schema = json_decode((string) $prompt->outputSchema?->schema, true);
    $stored = storedAccountForms($jana->id);
    expect($prompt->purpose)->toBe(PersonNameAsk::PURPOSE)
        ->and($prompt->thinking)->toBe(Thinking::Off)
        ->and(json_decode($prompt->messages[0]->content[0]->text, true))->toBe(['name' => 'Jana Horáková', 'kind' => 'individual'])
        ->and(array_keys($schema['properties']))->toBe(['short_name', 'initial', 'genitive', 'dative', 'accusative', 'instrumental', 'gender'])
        ->and([$stored['short_name'], $stored['initial']])->toBe(['Horáková', 'H'])
        ->and(json_decode($stored['name_forms'], true))->toEqual(['genitive' => 'Horákové', 'dative' => 'Horákové', 'accusative' => 'Horákovou', 'instrumental' => 'Horákovou'])
        ->and(CompanyContext::run($a->id, fn () => DB::table('model_calls')->where('purpose', PersonNameAsk::PURPOSE)->count()))->toBe(1);
});

it('účet bez jména, účet s tvary ani účet mimo firmu model nevolá', function () {
    $a = Companies::create('Hájek instalatérství');
    $nameless = Companies::user(['name' => ' ']);
    $known = Companies::user(['name' => 'Petr Novák']);
    $outsider = Companies::user(['name' => 'Jana Horáková']);
    DB::connection('pgsql_owner')->table('users')->where('id', $known->id)->update(['short_name' => 'Novák', 'initial' => 'N', 'name_forms' => json_encode(['genitive' => 'Nováka'])]);
    Companies::addMember($a, $nameless);
    Companies::addMember($a, $known);
    Companies::addMember(Companies::create('Cizí firma'), $outsider);
    $model = FakeModel::swap();

    foreach ([$nameless, $known, $outsider] as $user) {
        dispatch_sync(new FillAccountNameForms($a->id, $user->id));
    }

    expect($model->prompts())->toBe([])->and(storedAccountForms($outsider->id)['short_name'])->toBeNull();
});

it('odpověď, která dorazí až po opravě v Nastavení nebo po přejmenování, nic nepřepíše', function (Closure $meanwhile) {
    $a = Companies::create('Hájek instalatérství');
    $user = Companies::user(['name' => 'Jana Horáková']);
    Companies::addMember($a, $user);
    FakeModel::swap([function () use ($user, $meanwhile) {
        DB::connection('pgsql_owner')->table('users')->where('id', $user->id)->update($meanwhile());

        return formsAnswer();
    }]);

    dispatch_sync(new FillAccountNameForms($a->id, $user->id));

    $stored = storedAccountForms($user->id);
    expect($stored['short_name'])->not->toBe('Horáková');
})->with([
    'oprava v Nastavení' => [fn () => ['short_name' => 'Horáčková', 'initial' => 'H', 'name_forms' => json_encode(['genitive' => 'Horáčkové'])]],
    'přejmenování' => [fn () => ['name' => 'Petr Horák']],
]);

it('na odpověď modelu se nečeká v transakci', function () {
    $a = Companies::create('Hájek instalatérství');
    $jana = Companies::user(['name' => 'Jana Horáková']);
    Companies::addMember($a, $jana);
    $level = null;
    FakeModel::swap([function () use (&$level) {
        $level = DB::transactionLevel();

        return formsAnswer();
    }]);

    dispatch_sync(new FillAccountNameForms($a->id, $jana->id));

    expect($level)->toBe(0);
});

it('selhání modelu i odpověď mimo tvar nechají účet bez tvarů', function (Closure $answer, string $exception) {
    $a = Companies::create('Hájek instalatérství');
    $jana = Companies::user(['name' => 'Jana Horáková']);
    Companies::addMember($a, $jana);
    FakeModel::swap([$answer]);

    expect(fn () => dispatch_sync(new FillAccountNameForms($a->id, $jana->id)))->toThrow($exception);

    expect(storedAccountForms($jana->id)['short_name'])->toBeNull();
})->with([
    'výpadek' => [fn () => throw new ModelFailed('výpadek'), ModelFailed::class],
    'chybí pád' => [fn () => formsAnswer(['dative' => '']), RuntimeException::class],
]);
