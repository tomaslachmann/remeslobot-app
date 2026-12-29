<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Thinking;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Actions\NamePerson;
use App\Domain\People\Names\FillPersonNameForms;
use App\Domain\People\Names\PersonNameAsk;
use App\Domain\People\PersonKind;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;

/*
 * Tvary jména na pozadí (#458): pojmenování pošle job z konzumenta logu, job se zeptá modelu přes
 * port a uloží, co vrátil. Člověk bez jména nebo s tvary model nevolá a selhání modelu člověka
 * nechá se jménem. Konzument vidí jen commitnuté události, proto čistá databáze.
 */

uses(CleanDatabase::class);

function janaFormsJson(array $extra = []): string
{
    return json_encode(['short_name' => 'Horáková', 'initial' => 'H', 'genitive' => 'Horákové', 'dative' => 'Horákové', 'accusative' => 'Horákovou', 'instrumental' => 'Horákovou', 'gender' => 'unknown', ...$extra], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
}

it('pojmenovaný člověk pošle job do fronty assistant, nepojmenovaný žádný', function () {
    $a = Companies::create('Hájek instalatérství');
    Queue::fake();
    app(EventConsumers::class)->run();

    $named = People::create($a, 'Jana Horáková', '+420 777 123 456');
    People::messageFrom($a, '+420 603 118 427');
    app(EventConsumers::class)->run();

    Queue::assertPushedOn('assistant', FillPersonNameForms::class, fn (FillPersonNameForms $job) => [$job->companyId, $job->personId] === [$a->id, $named]);
    Queue::assertPushed(FillPersonNameForms::class, 1);
});

it('job se zeptá modelu na jméno jako data se schématem a uloží odpověď', function () {
    $a = Companies::create('Hájek instalatérství');
    $id = People::create($a, 'Ing. Jana Horáková', '+420 777 123 456');
    $model = FakeModel::swap([Reply::withText(janaFormsJson())]);

    dispatch_sync(new FillPersonNameForms($a->id, $id));

    /** @var Prompt $prompt */
    $prompt = $model->prompts()[0];
    $person = People::load($a, $id)['person'];

    expect($prompt->purpose)->toBe(PersonNameAsk::PURPOSE)
        ->and($prompt->thinking)->toBe(Thinking::Off)
        ->and(json_decode($prompt->messages[0]->content[0]->text, true))->toBe(['name' => 'Ing. Jana Horáková', 'kind' => 'individual'])
        ->and(array_keys(json_decode((string) $prompt->outputSchema?->schema, true)['properties']))->toBe(['short_name', 'initial', 'genitive', 'dative', 'accusative', 'instrumental', 'gender'])
        ->and($person->short_name)->toBe('Horáková')
        ->and($person->initial)->toBe('H')
        ->and($person->name_forms['instrumental'])->toBe('Horákovou')
        ->and($person->display_name)->toBe('Ing. Jana Horáková');
});

it('sloučený člověk model nevolá: tvary by stráž zápisu odmítla', function () {
    $a = Companies::create('Hájek instalatérství');
    $into = People::create($a, 'Jana Horáková', '+420 777 123 456');
    $from = People::create($a, 'Jana H.', '+420 777 123 457');
    People::merge($a, $from, $into);
    $model = FakeModel::swap([Reply::withText(janaFormsJson())]);

    dispatch_sync(new FillPersonNameForms($a->id, $from));

    expect($model->prompts())->toBe([])
        ->and(People::load($a, $from)['person']->short_name)->toBeNull();
});

it('firma jde modelu jako organizace', function () {
    $a = Companies::create('Hájek instalatérství');
    $created = People::run($a, new CreatePerson('SVJ Lipová 12', PersonKind::Organization));
    $model = FakeModel::swap([Reply::withText(janaFormsJson())]);

    dispatch_sync(new FillPersonNameForms($a->id, $created->data['person_id']));

    expect(json_decode($model->prompts()[0]->messages[0]->content[0]->text, true))->toBe(['name' => 'SVJ Lipová 12', 'kind' => 'organization']);
});

it('na odpověď modelu se nečeká v transakci', function () {
    $a = Companies::create('Hájek instalatérství');
    $id = People::create($a, 'Jana Horáková', '+420 777 123 456');
    $level = null;
    FakeModel::swap([function () use (&$level) {
        $level = DB::transactionLevel();

        return Reply::withText(janaFormsJson());
    }]);

    dispatch_sync(new FillPersonNameForms($a->id, $id));

    expect($level)->toBe(0);
});

it('odpověď, která dorazí až po výmazu člověka, tvary nevrátí', function () {
    $a = Companies::create('Hájek instalatérství');
    $id = People::create($a, 'Jana Horáková', '+420 777 123 456');
    FakeModel::swap([function () use ($id) {
        DB::connection('pgsql_owner')->table('persons')->where('id', $id)->update(['display_name' => null]);

        return Reply::withText(janaFormsJson());
    }]);

    dispatch_sync(new FillPersonNameForms($a->id, $id));

    expect(People::load($a, $id)['person']->short_name)->toBeNull();
});

it('člověk bez jména ani člověk s tvary model nevolá', function () {
    $a = Companies::create('Hájek instalatérství');
    $unnamed = People::messageFrom($a, '+420 603 118 427');
    $done = People::create($a, 'Josef Malý', '+420 777 123 456');
    People::run($a, new NamePerson($done, null, json_decode(janaFormsJson(), true)));
    $model = FakeModel::swap();

    dispatch_sync(new FillPersonNameForms($a->id, $unnamed));
    dispatch_sync(new FillPersonNameForms($a->id, $done));

    expect($model->prompts())->toBe([]);
});

it('job s člověkem jiné firmy model nevolá a nic nezapíše', function () {
    $a = Companies::create('Hájek instalatérství');
    $b = Companies::create('Cizí firma');
    $foreign = People::create($b, 'Jana Horáková', '+420 777 123 456');
    $model = FakeModel::swap();

    dispatch_sync(new FillPersonNameForms($a->id, $foreign));

    expect($model->prompts())->toBe([])
        ->and(People::load($b, $foreign)['person']->short_name)->toBeNull();
});

it('selhání modelu člověka nezablokuje: zůstane se jménem a bez tvarů', function () {
    $a = Companies::create('Hájek instalatérství');
    $id = People::create($a, 'Jana Horáková', '+420 777 123 456');
    FakeModel::swap([fn () => throw new ModelFailed('výpadek')]);

    expect(fn () => dispatch_sync(new FillPersonNameForms($a->id, $id)))->toThrow(ModelFailed::class);

    $person = People::load($a, $id)['person'];
    expect($person->display_name)->toBe('Jana Horáková')->and($person->short_name)->toBeNull();
});

it('odpověď mimo tvar se nezapíše', function (string $answer) {
    $a = Companies::create('Hájek instalatérství');
    $id = People::create($a, 'Jana Horáková', '+420 777 123 456');
    FakeModel::swap([Reply::withText($answer)]);

    expect(fn () => dispatch_sync(new FillPersonNameForms($a->id, $id)))->toThrow(RuntimeException::class);

    expect(People::load($a, $id)['person']->short_name)->toBeNull();
})->with([
    'prázdné pole' => [str_replace('"Horákové"', '""', janaFormsJson())],
    'rod mimo výčet' => [janaFormsJson(['gender' => 'žena'])],
    'dlouhá iniciála' => [str_replace('"H"', '"Hor"', janaFormsJson())],
]);

it('polovina tvarů v databázi neprojde', function () {
    $a = Companies::create('Hájek instalatérství');
    $id = People::create($a, 'Jana Horáková', '+420 777 123 456');

    expect(fn () => DB::connection('pgsql_owner')->table('persons')->where('id', $id)->update(['short_name' => 'Horáková']))
        ->toThrow(QueryException::class, 'persons_name_forms_together_check');
});

it('tvary bez jména v databázi neprojdou', function () {
    $a = Companies::create('Hájek instalatérství');
    $id = People::create($a, 'Jana Horáková', '+420 777 123 456');
    People::run($a, new NamePerson($id, null, json_decode(janaFormsJson(), true)));

    expect(fn () => DB::connection('pgsql_owner')->table('persons')->where('id', $id)->update(['display_name' => null]))
        ->toThrow(QueryException::class, 'persons_name_forms_need_name_check');
});

it('rod přijde touž otázkou jako tvary; nejistý se nezapíše a tvary neshodí', function (array $answer, ?string $gender) {
    $a = Companies::create('Hájek instalatérství');
    $id = People::create($a, 'Jana Horáková', '+420 777 123 456');
    $model = FakeModel::swap([Reply::withText(janaFormsJson($answer))]);

    dispatch_sync(new FillPersonNameForms($a->id, $id));

    $person = People::load($a, $id)['person'];
    expect($model->prompts())->toHaveCount(1)
        ->and([$person->short_name, $person->gender?->value])->toBe(['Horáková', $gender]);
})->with([
    'žena' => [['gender' => 'female'], 'female'],
    'muž' => [['gender' => 'male'], 'male'],
    'nejisté jméno' => [['gender' => 'unknown'], null],
]);

it('firma rod nemá, ani když ho model řekne', function () {
    $a = Companies::create('Hájek instalatérství');
    $id = People::run($a, new CreatePerson('SVJ Lipová 12', PersonKind::Organization))->data['person_id'];
    FakeModel::swap([Reply::withText(janaFormsJson(['gender' => 'female']))]);

    dispatch_sync(new FillPersonNameForms($a->id, $id));

    $person = People::load($a, $id)['person'];
    expect([$person->short_name, $person->gender])->toBe(['Horáková', null])
        ->and($person->lacksGender())->toBeFalse();
});

it('starší záznam s tvary bez rodu ho dostane, až když se o něj řekne, a tvary mu zůstanou', function () {
    $a = Companies::create('Hájek instalatérství');
    $id = People::create($a, 'Jana Horáková', '+420 777 123 456');
    People::run($a, new NamePerson($id, null, [...json_decode(janaFormsJson(), true), 'short_name' => 'Janička']));
    $model = FakeModel::swap([Reply::withText(janaFormsJson(['gender' => 'female']))]);

    dispatch_sync(new FillPersonNameForms($a->id, $id));
    $ordinary = count($model->prompts());
    dispatch_sync(FillPersonNameForms::forGender($a->id, $id));
    dispatch_sync(FillPersonNameForms::forGender($a->id, $id));

    $person = People::load($a, $id)['person'];
    expect([$ordinary, count($model->prompts())])->toBe([0, 1])
        ->and([$person->short_name, $person->gender?->value])->toBe(['Janička', 'female']);
});

it('na rod se u jednoho jména ptá jednou, i když ho neprozradí; po přejmenování znovu', function () {
    $a = Companies::create('Hájek instalatérství');
    $id = People::create($a, 'Saša Nováková', '+420 777 123 456');
    $forms = json_decode(janaFormsJson(), true);
    People::run($a, new NamePerson($id, null, $forms));
    $model = FakeModel::swap([Reply::withText(janaFormsJson(['gender' => 'unknown'])), Reply::withText(janaFormsJson(['gender' => 'female']))]);

    dispatch_sync(FillPersonNameForms::forGender($a->id, $id));
    dispatch_sync(FillPersonNameForms::forGender($a->id, $id));
    $asked = count($model->prompts());
    People::run($a, new NamePerson($id, 'Jana Horáková', $forms));
    dispatch_sync(FillPersonNameForms::forGender($a->id, $id));

    expect([$asked, count($model->prompts()), People::load($a, $id)['person']->gender?->value])->toBe([1, 2, 'female']);
});

it('o rod člověka jiné firmy se model nezeptá a nic nezapíše', function () {
    $a = Companies::create('Hájek instalatérství');
    $b = Companies::create('Cizí firma');
    $foreign = People::create($b, 'Jana Horáková', '+420 777 123 456');
    $model = FakeModel::swap();

    dispatch_sync(FillPersonNameForms::forGender($a->id, $foreign));

    expect($model->prompts())->toBe([])
        ->and(People::load($b, $foreign)['person']->gender)->toBeNull();
});

it('odpověď ke starému jménu po přejmenování rod ani tvary nezapíše', function () {
    $a = Companies::create('Hájek instalatérství');
    $id = People::create($a, 'Jana Horáková', '+420 777 123 456');
    FakeModel::swap([function () use ($a, $id) {
        People::run($a, new NamePerson($id, 'Petr Horák', [...json_decode(janaFormsJson(), true), 'short_name' => 'Horák']));

        return Reply::withText(janaFormsJson(['gender' => 'female']));
    }]);

    dispatch_sync(new FillPersonNameForms($a->id, $id));

    $person = People::load($a, $id)['person'];
    expect([$person->display_name, $person->short_name, $person->gender])->toBe(['Petr Horák', 'Horák', null]);
});

it('rod mimo výčet, bez jména nebo u firmy databáze nepustí', function (array $row) {
    $a = Companies::create('Hájek instalatérství');
    $id = People::create($a, 'Jana Horáková', '+420 777 123 456');

    expect(fn () => DB::connection('pgsql_owner')->table('persons')->where('id', $id)->update($row))->toThrow(QueryException::class, 'persons_gender_check');
})->with([
    'mimo výčet' => [['gender' => 'unknown']],
    'bez jména' => [['gender' => 'female', 'display_name' => null]],
    'firma' => [['gender' => 'female', 'kind' => 'organization']],
]);
