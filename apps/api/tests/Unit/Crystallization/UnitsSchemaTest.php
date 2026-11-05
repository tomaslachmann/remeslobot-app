<?php

use App\Domain\Ai\SchemaValidator;
use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Schemas\WindowSchemas;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Values\Unit\UnitValue;
use App\Domain\Crystallization\Values\ValueKinds;
use App\Domain\Units\Unit;
use Tests\Support\Contracts;
use Tests\Support\Crystallization\DictationRun;
use Tests\TestCase;

uses(TestCase::class);

it('schéma pro model i kontrakt klienta nabízejí stejný pevný seznam', function () {
    $model = app(ValueKinds::class)->schema(UnitValue::NAME);
    $openapi = json_decode(Contracts::read('openapi.json'), true);

    expect($model['properties']['value']['enum'])->toBe(Unit::values())
        ->and($openapi['components']['schemas']['Unit']['enum'])->toBe(Unit::values())
        ->and($openapi['components']['schemas']['Unit']['x-unit-catalog'])->toBe(array_reduce(Unit::cases(), function (array $items, Unit $unit) {
            $items[$unit->value] = ['label' => $unit->label(), 'documentCode' => $unit->documentCode()];

            return $items;
        }, []))
        ->and($model['properties']['value']['description'])->toContain('zeptej se', 'package = bal.');
});

it('přijme jen schválené hodnoty jednotek', function () {
    $kind = new UnitValue;
    foreach (Unit::cases() as $unit) {
        expect($kind->valid(['value' => $unit->value]))->toBeTrue();
    }
    foreach (['bm', 'kýbl', '', 'metre ', 1, null] as $invalid) {
        expect($kind->valid(['value' => $invalid]))->toBeFalse();
    }
});

it('schéma obou druhů vět dovolí otázku s nabízenými jednotkami, ale odmítne jednotku mimo seznam', function (string $sentence) {
    $block = new Block(sentenceKind: $sentence);
    $schemas = app(WindowSchemas::class);
    $unit = ['kind' => 'unit', 'value' => 'package'];
    $output = [
        'sentence_kind' => $sentence, 'changes' => [], 'new_rows' => [], 'corrections' => [],
        'questions' => [['slot' => 'rows[r1].unit', 'question' => 'Myslíš balení?', 'options' => [$unit]]],
        'remainder' => '',
    ];
    $schema = $schemas->next($block)->schema;
    $json = fn (array $data) => json_encode($data, JSON_THROW_ON_ERROR);
    expect(SchemaValidator::violations($schema, $json($output)))->toBe([]);
    $question = $schemas->read($block, $output)->delta->questions[0];
    expect($question->slot)->toBe('rows[r1].unit')->and($question->text)->toBe('Myslíš balení?')
        ->and($question->options[0]->data)->toBe($unit);
    $output['questions'][0]['options'][0]['value'] = 'kýbl';
    expect(SchemaValidator::violations($schema, $json($output)))->not->toBe([]);
})->with(['invoice', 'item']);

it('otázka na jednotku nového řádku projde až do stabilizátoru bez dosazené hodnoty', function (string $sentence) {
    $run = new DictationRun(...app(SentenceKinds::class)->all());
    $run->segment('Práce za kýbl');
    $run->apply(new Delta($sentence));
    $schemas = app(WindowSchemas::class);
    $output = [
        'sentence_kind' => $sentence, 'changes' => [],
        'new_rows' => [['tmp_id' => 't1', 'values' => []]], 'corrections' => [],
        'questions' => [['slot' => 'new_rows[t1].unit', 'question' => 'Jakou jednotku myslíš?', 'options' => [
            ['kind' => 'unit', 'value' => 'package'], ['kind' => 'unit', 'value' => 'piece'],
        ]]], 'remainder' => '',
    ];
    expect(SchemaValidator::violations($schemas->next($run->block())->schema, json_encode($output, JSON_THROW_ON_ERROR)))->toBe([]);
    $result = $run->apply($schemas->read($run->block(), $output)->delta);
    $question = $result->block->questions(app(SentenceKinds::class)->get($sentence)->slots())[0];
    expect($result->discarded)->toBe([])->and($question->slot)->toBe('rows[r1].unit')
        ->and(array_map(fn ($option) => $option->data['value'], $question->options))->toBe(['package', 'piece'])
        ->and($result->block->slot('rows[r1].unit')->value)->toBeNull();
})->with(['invoice', 'item']);
