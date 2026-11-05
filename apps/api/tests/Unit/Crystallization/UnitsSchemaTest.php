<?php

use App\Domain\Ai\SchemaValidator;
use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Schemas\WindowSchemas;
use App\Domain\Crystallization\Values\Unit\UnitValue;
use App\Domain\Crystallization\Values\ValueKinds;
use App\Domain\Units\Unit;
use Tests\Support\Contracts;
use Tests\TestCase;

uses(TestCase::class);

it('schéma pro model i kontrakt klienta nabízejí stejný pevný seznam', function () {
    $model = app(ValueKinds::class)->schema(UnitValue::NAME);
    $openapi = json_decode(Contracts::read('openapi.json'), true);

    expect($model['properties']['value']['enum'])->toBe(Unit::values())
        ->and($openapi['components']['schemas']['Unit']['enum'])->toBe(Unit::values())
        ->and($model['properties']['value']['description'])->toContain('zeptej se');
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
