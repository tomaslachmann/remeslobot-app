<?php

use App\Domain\Ai\OpaqueBlock;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;

it('blok odpovědi, schéma i vstup nástroje drží surový JSON: vnořené {} zůstane objektem', function () {
    $json = '{"a":{},"b":[]}';
    $volani = new ToolCall('toolu_1', 'hledej', $json);

    expect(json_encode(new OpaqueBlock($json)))->toBe($json)
        ->and(json_encode(new Tool('hledej', 'Hledá.', $json), JSON_UNESCAPED_UNICODE))->toBe('{"name":"hledej","description":"Hledá.","input_schema":'.$json.'}')
        ->and(json_encode($volani))->toBe('{"type":"tool_use","id":"toolu_1","name":"hledej","input":'.$json.'}')
        ->and($volani->input)->toBe(['a' => [], 'b' => []]);
});

it('odmítne surový JSON, který není objekt', function (Closure $vytvor) {
    expect(fn () => $vytvor('[]'))->toThrow(InvalidArgumentException::class, 'musí být JSON objekt')
        ->and(fn () => $vytvor('{'))->toThrow(InvalidArgumentException::class, 'není platný JSON');
})->with([
    'blok odpovědi' => fn (string $json) => new OpaqueBlock($json),
    'schéma nástroje' => fn (string $json) => new Tool('hledej', 'Hledá.', $json),
    'vstup nástroje' => fn (string $json) => new ToolCall('toolu_1', 'hledej', $json),
]);
