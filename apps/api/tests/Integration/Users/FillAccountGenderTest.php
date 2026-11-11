<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Ai\Thinking;
use App\Domain\Events\EventConsumers;
use App\Domain\Users\Gender\AccountGenderAsk;
use App\Domain\Users\Gender\FillAccountGender;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;

/*
 * Rod účtu na pozadí (#992, zakladatel 11. 11. 2026: „Model při vstupu do firmy“): přijaté členství
 * pošle job z konzumenta logu, job se zeptá modelu přes port za firmu a zapíše rod. Účet bez jména
 * nebo s rodem model nevolá, nejistá odpověď ani selhání modelu nic nezapíše. Konzument vidí jen
 * commitnuté události, proto čistá databáze.
 */

uses(CleanDatabase::class);

function genderAnswer(string $gender): Reply
{
    return Reply::withText(json_encode(['gender' => $gender], JSON_THROW_ON_ERROR));
}

function accountGender(string $userId): ?string
{
    return DB::connection('pgsql_owner')->table('users')->where('id', $userId)->value('gender');
}

it('vstup do firmy pošle job do fronty assistant za tu firmu', function () {
    $a = Companies::create('Hájek instalatérství');
    Queue::fake();
    app(EventConsumers::class)->run();

    $jana = Companies::user(['name' => 'Jana Horáková']);
    Companies::addMember($a, $jana);
    app(EventConsumers::class)->run();

    Queue::assertPushedOn('assistant', FillAccountGender::class, fn (FillAccountGender $job) => [$job->companyId, $job->userId] === [$a->id, $jana->id]);
    Queue::assertPushed(FillAccountGender::class, 1);
});

it('job se zeptá modelu na jméno jako data se schématem a zapíše rod', function () {
    $a = Companies::create('Hájek instalatérství');
    $jana = Companies::user(['name' => 'Jana Horáková']);
    Companies::addMember($a, $jana);
    $model = FakeModel::swap([genderAnswer('female')]);

    dispatch_sync(new FillAccountGender($a->id, $jana->id));

    /** @var Prompt $prompt */
    $prompt = $model->prompts()[0];
    $schema = json_decode((string) $prompt->outputSchema?->schema, true);
    expect($prompt->purpose)->toBe(AccountGenderAsk::PURPOSE)
        ->and($prompt->thinking)->toBe(Thinking::Off)
        ->and(json_decode($prompt->messages[0]->content[0]->text, true))->toBe(['name' => 'Jana Horáková'])
        ->and($schema['properties']['gender']['enum'])->toBe(['female', 'male', 'unknown'])
        ->and(accountGender($jana->id))->toBe('female')
        ->and(CompanyContext::run($a->id, fn () => DB::table('model_calls')->where('purpose', AccountGenderAsk::PURPOSE)->count()))->toBe(1);
});

it('když model rod ze jména jistě nepozná, účet zůstane bez rodu', function () {
    $a = Companies::create('Hájek instalatérství');
    $sasa = Companies::user(['name' => 'Saša']);
    Companies::addMember($a, $sasa);
    FakeModel::swap([genderAnswer('unknown')]);

    dispatch_sync(new FillAccountGender($a->id, $sasa->id));

    expect(accountGender($sasa->id))->toBeNull();
});

it('účet bez jména, účet s rodem ani účet mimo firmu model nevolá', function () {
    $a = Companies::create('Hájek instalatérství');
    $nameless = Companies::user(['name' => ' ']);
    $known = Companies::user(['name' => 'Petr Novák', 'gender' => 'male']);
    $outsider = Companies::user(['name' => 'Jana Horáková']);
    Companies::addMember($a, $nameless);
    Companies::addMember($a, $known);
    Companies::addMember(Companies::create('Cizí firma'), $outsider);
    $model = FakeModel::swap();

    foreach ([$nameless, $known, $outsider] as $user) {
        dispatch_sync(new FillAccountGender($a->id, $user->id));
    }

    expect($model->prompts())->toBe([])->and(accountGender($outsider->id))->toBeNull();
});

it('odpověď, která dorazí až po přejmenování účtu, rod nezapíše', function () {
    $a = Companies::create('Hájek instalatérství');
    $user = Companies::user(['name' => 'Jana Horáková']);
    Companies::addMember($a, $user);
    FakeModel::swap([function () use ($user) {
        DB::connection('pgsql_owner')->table('users')->where('id', $user->id)->update(['name' => 'Petr Horák']);

        return genderAnswer('female');
    }]);

    dispatch_sync(new FillAccountGender($a->id, $user->id));

    expect(accountGender($user->id))->toBeNull();
});

it('na odpověď modelu se nečeká v transakci', function () {
    $a = Companies::create('Hájek instalatérství');
    $jana = Companies::user(['name' => 'Jana Horáková']);
    Companies::addMember($a, $jana);
    $level = null;
    FakeModel::swap([function () use (&$level) {
        $level = DB::transactionLevel();

        return genderAnswer('female');
    }]);

    dispatch_sync(new FillAccountGender($a->id, $jana->id));

    expect($level)->toBe(0);
});

it('selhání modelu účet nechá bez rodu', function () {
    $a = Companies::create('Hájek instalatérství');
    $jana = Companies::user(['name' => 'Jana Horáková']);
    Companies::addMember($a, $jana);
    FakeModel::swap([fn () => throw new ModelFailed('výpadek')]);

    expect(fn () => dispatch_sync(new FillAccountGender($a->id, $jana->id)))->toThrow(ModelFailed::class);

    expect(accountGender($jana->id))->toBeNull();
});

it('odpověď mimo schéma odmítne port a rod se nezapíše', function (string $answer) {
    $a = Companies::create('Hájek instalatérství');
    $jana = Companies::user(['name' => 'Jana Horáková']);
    Companies::addMember($a, $jana);
    FakeModel::swap([Reply::withText($answer)]);

    expect(fn () => dispatch_sync(new FillAccountGender($a->id, $jana->id)))->toThrow(ModelFailed::class, 'neodpovídá schématu');

    expect(accountGender($jana->id))->toBeNull();
})->with([
    'rod mimo výčet' => ['{"gender":"other"}'],
    'bez rodu' => ['{}'],
]);

it('useknutá nebo odmítnutá odpověď je selhání modelu a rod se nezapíše', function (StopReason $stop) {
    $a = Companies::create('Hájek instalatérství');
    $jana = Companies::user(['name' => 'Jana Horáková']);
    Companies::addMember($a, $jana);
    FakeModel::swap([new Reply([new Text('{"gender":')], $stop)]);

    expect(fn () => dispatch_sync(new FillAccountGender($a->id, $jana->id)))->toThrow(ModelFailed::class, 'Model rod nedal');

    expect(accountGender($jana->id))->toBeNull();
})->with([StopReason::MaxTokens, StopReason::Refused]);
