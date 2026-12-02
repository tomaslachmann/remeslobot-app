<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\ToolMemory\ToolRecord;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Assistant\Tools\TurnTools;
use Tests\Support\Assistant\LookupTool;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Drawer\SummedRecordKind;

/*
 * Nepřehrávané výsledky v paměti nástrojů (#1663): nástroj označí výsledek `inputOnly()` a v dalším tahu je z něj jen
 * řádek se vstupem a značkou; výsledek se ani neuloží. Součty peněz (`get_total`) a výsledek s podezřením z karantény.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-09 10:00');
    ['scene' => $this->scene] = RecordTools::scene();
    SummedRecordKind::register(['Adam Novák' => 'payer-net', 'Bedřich Novák' => 'cash']);
    app()->forgetInstance(TurnTools::class);
    TradesmanTurns::install();
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

it('součet z get_total v dřívějším tahu: v bloku jen řádek se vstupem a značkou, výsledek ani není uložen', function () {
    $first = TradesmanTurns::ask($this->scene, 'Kolik mi lidi dluží?', [Reply::withToolCall(GetTotalTool::NAME, ['kind' => SummedRecordKind::NAME, 'measure' => SummedRecordKind::OWED]), Reply::withText('Hotovo.'), ReplyTurns::checkPasses()]);
    Turns::drainEvents();
    $record = ToolMemories::records($this->scene->company)[0];
    $phrase = json_decode(explode("\n\n", ReplyTurns::results($first)[0][0])[0], true, flags: JSON_THROW_ON_ERROR)['body']['phrase'];

    TimeTravel::to($this, '2026-11-09 10:04');
    $system = ToolMemories::system(ToolMemories::say($this->scene, 'A teď?'));

    expect([$record->replay, $record->result])->toBe([ToolRecord::REPLAY_INPUT_ONLY, ''])
        ->and($system)->toContain('get_total {')->toContain(ToolMemoryBlock::MARKER_INPUT_ONLY)->not->toContain(ToolMemoryBlock::MARKER)->not->toContain($phrase);
});

it('výsledek, který nástroj označí podezřením z karantény, se přehraje jen vstupem se značkou; neoznačený celý', function (bool $suspected, bool $replayed) {
    LookupTool::$inputOnly = $suspected;
    LookupTool::$texts = ['TEXT-OD-ZAKAZNIKA'];
    app()->tag([LookupTool::class], AssistantServiceProvider::TOOLS);
    app()->forgetInstance(TurnTools::class);
    ToolMemories::say($this->scene, 'Co je nového?', Reply::withToolCall('lookup', []));

    TimeTravel::to($this, '2026-11-09 10:04');
    $system = ToolMemories::system(ToolMemories::say($this->scene, 'A teď?'));

    expect(str_contains($system, 'TEXT-OD-ZAKAZNIKA'))->toBe($replayed)
        ->and(str_contains($system, ToolMemoryBlock::MARKER_INPUT_ONLY))->toBe(! $replayed)
        ->and(str_contains($system, ' lookup'))->toBeTrue();
})->with(['s příznakem' => [true, false], 'bez příznaku' => [false, true]]);
