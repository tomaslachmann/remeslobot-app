<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\NamePerson;
use App\Domain\People\Names\FillPersonNameForms;
use App\Domain\People\Names\PersonNameAsk;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\People;

/*
 * Tvary jména na pozadí (#458): pojmenování pošle job z konzumenta logu, job se zeptá modelu přes
 * port a uloží, co vrátil. Člověk bez jména nebo s tvary model nevolá a selhání modelu člověka
 * nechá se jménem. Konzument vidí jen commitnuté události, proto čistá databáze.
 */

uses(CistaDatabaze::class);

function janaFormsJson(): string
{
    return json_encode(['short_name' => 'Horáková', 'initial' => 'H', 'genitive' => 'Horákové', 'dative' => 'Horákové', 'accusative' => 'Horákovou', 'instrumental' => 'Horákovou'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
}

it('pojmenovaný člověk pošle job do fronty assistant, nepojmenovaný žádný', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    Queue::fake();
    app(EventConsumers::class)->run();

    $named = People::create($a, 'Jana Horáková', '+420 777 123 456');
    People::messageFrom($a, '+420 603 118 427');
    app(EventConsumers::class)->run();

    Queue::assertPushedOn('assistant', FillPersonNameForms::class, fn (FillPersonNameForms $job) => [$job->companyId, $job->personId] === [$a->id, $named]);
    Queue::assertPushed(FillPersonNameForms::class, 1);
});

it('job se zeptá modelu na jméno jako data se schématem a uloží odpověď', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $id = People::create($a, 'Ing. Jana Horáková', '+420 777 123 456');
    $model = FakeModel::swap([Reply::withText(janaFormsJson())]);

    dispatch_sync(new FillPersonNameForms($a->id, $id));

    /** @var Prompt $prompt */
    $prompt = $model->prompts()[0];
    $person = People::load($a, $id)['person'];

    expect($prompt->purpose)->toBe(PersonNameAsk::PURPOSE)
        ->and(json_decode($prompt->messages[0]->content[0]->text, true))->toBe(['name' => 'Ing. Jana Horáková', 'kind' => 'individual'])
        ->and(array_keys(json_decode((string) $prompt->outputSchema?->schema, true)['properties']))->toBe(['short_name', 'initial', 'genitive', 'dative', 'accusative', 'instrumental'])
        ->and($person->short_name)->toBe('Horáková')
        ->and($person->initial)->toBe('H')
        ->and($person->name_forms['instrumental'])->toBe('Horákovou')
        ->and($person->display_name)->toBe('Ing. Jana Horáková');
});

it('člověk bez jména ani člověk s tvary model nevolá', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $unnamed = People::messageFrom($a, '+420 603 118 427');
    $done = People::create($a, 'Josef Malý', '+420 777 123 456');
    People::run($a, new NamePerson($done, null, json_decode(janaFormsJson(), true)));
    $model = FakeModel::swap();

    dispatch_sync(new FillPersonNameForms($a->id, $unnamed));
    dispatch_sync(new FillPersonNameForms($a->id, $done));

    expect($model->prompts())->toBe([]);
});

it('job s člověkem jiné firmy model nevolá a nic nezapíše', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $b = Firmy::vytvor('Cizí firma');
    $foreign = People::create($b, 'Jana Horáková', '+420 777 123 456');
    $model = FakeModel::swap();

    dispatch_sync(new FillPersonNameForms($a->id, $foreign));

    expect($model->prompts())->toBe([])
        ->and(People::load($b, $foreign)['person']->short_name)->toBeNull();
});

it('selhání modelu člověka nezablokuje: zůstane se jménem a bez tvarů', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $id = People::create($a, 'Jana Horáková', '+420 777 123 456');
    FakeModel::swap([fn () => throw new ModelFailed('výpadek')]);

    expect(fn () => dispatch_sync(new FillPersonNameForms($a->id, $id)))->toThrow(ModelFailed::class);

    $person = People::load($a, $id)['person'];
    expect($person->display_name)->toBe('Jana Horáková')->and($person->short_name)->toBeNull();
});

it('odpověď mimo tvar se nezapíše', function (string $answer) {
    $a = Firmy::vytvor('Hájek instalatérství');
    $id = People::create($a, 'Jana Horáková', '+420 777 123 456');
    FakeModel::swap([Reply::withText($answer)]);

    expect(fn () => dispatch_sync(new FillPersonNameForms($a->id, $id)))->toThrow(RuntimeException::class);

    expect(People::load($a, $id)['person']->short_name)->toBeNull();
})->with([
    'prázdné pole' => [str_replace('"Horákové"', '""', janaFormsJson())],
    'dlouhá iniciála' => [str_replace('"H"', '"Hor"', janaFormsJson())],
]);

it('polovina tvarů v databázi neprojde', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $id = People::create($a, 'Jana Horáková', '+420 777 123 456');

    expect(fn () => DB::connection('pgsql_owner')->table('persons')->where('id', $id)->update(['short_name' => 'Horáková']))
        ->toThrow(QueryException::class, 'persons_name_forms_together_check');
});
