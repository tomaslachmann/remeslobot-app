<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\Reply;
use App\Domain\Ai\SchemaValidator;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\Internal\ToolCalls;
use Tests\Support\Assistant\CountingGate;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteNote;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\Rooms;

/*
 * Vstup nestrict nástroje ověří vykonavatel validátorem portu (#345, návrh §1.7): neplatný vstup
 * se neprovede a model dostane porušení jako `tool_result` s chybou, aby volání opravil.
 */

uses(CistaDatabaze::class);

beforeEach(fn () => Turns::registerTestModules());

it('neplatný vstup nestrict nástroje vrátí modelu chybu z validátoru portu a nástroj se neprovede', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Zapište si to.')->roomId;
    $model = FakeModel::swap([Reply::withToolCall('write_note', ['text' => 5], id: 'call_bad'), Reply::withText('Předám to.')]);

    Turns::run($a, $room);
    $violations = SchemaValidator::violations('{"type":"object","properties":{"text":{"type":"string"}},"required":["text"]}', '{"text":5}');

    expect($violations)->not->toBe([])
        ->and(WriteNote::$executed)->toBe([])
        ->and(CountingGate::$decided)->toBe([])
        ->and($model->prompts()[1]->messages[2])->toEqual(Message::toolResults(
            new ToolResult('call_bad', ToolCalls::INVALID_INPUT.' '.implode('; ', $violations), true),
        ))
        ->and(Turns::steps($a))->toContain('gate_decision:reject');
});

it('platný vstup téhož nástroje projde bránou a provede se', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Zapište si to.')->roomId;
    FakeModel::swap([Reply::withToolCall('write_note', ['text' => 'zvonit dvakrát'], id: 'call_ok'), Reply::withText('Předám to.')]);

    Turns::run($a, $room);

    expect(WriteNote::$executed)->toBe(['zvonit dvakrát'])
        ->and(CountingGate::$decided)->toBe(['call_ok']);
});
