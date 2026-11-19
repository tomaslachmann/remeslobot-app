<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\Charset\Cyrillic;
use App\Domain\Assistant\Internal\TurnLoop;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteNote;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rooms;

/*
 * Text od modelu bez azbuky (#1209, zakladatel 19. 11. 2026: „proste kontrola od modelu“, v každém režimu):
 * volání nástroje s azbukou v textu brána neprovede a model dostane výtku (krok `charset`), odpověď bez nástroje
 * s azbukou jde zpět Báře k přepsání stejným mechanismem jako výtka režimu a po stropu vrácených odpovědí
 * tah skončí zálohou (řemeslník nedostane text s azbukou).
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

const CYRILLIC_TEXT = 'Dělаš malování?';

it('volání nástroje s azbukou se neprovede, model dostane výtku a opravené volání projde', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Zapište si to.')->roomId;
    Turns::registerTestModules();
    $model = FakeModel::swap([
        Reply::withToolCall('write_note', ['text' => CYRILLIC_TEXT], id: 'call_bad'),
        Reply::withToolCall('write_note', ['text' => 'Děláš malování?'], id: 'call_ok'),
        Reply::withText('Předám to.'),
        ReplyTurns::forcedFails(),
    ]);

    Turns::run($a, $room);
    [$result] = $model->prompts()[1]->messages[2]->content;

    expect($result)->toEqual(new ToolResult('call_bad', Cyrillic::rebuke('Dělаš'), true))
        ->and(WriteNote::$executed)->toBe(['Děláš malování?'])
        ->and(Turns::steps($a))->toContain('gate_decision:reject');
});

it('čeština s diakritikou ve vstupu nástroje projde bez výtky', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Zapište si to.')->roomId;
    Turns::registerTestModules();
    FakeModel::swap([Reply::withToolCall('write_note', ['text' => 'Příliš žluťoučký kůň'], id: 'call_ok'), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);

    Turns::run($a, $room);

    expect(WriteNote::$executed)->toBe(['Příliš žluťoučký kůň']);
});

it('odpověď řemeslníkovi s azbukou dostane Bára zpět k přepsání a řemeslník uvidí jen opravenou', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    TradesmanTurns::install();
    $scene = Appointments::scene();
    $model = TradesmanTurns::ask($scene, 'Co děláme zítra?', [Reply::withText('Nejdřív se обычně přijede.'), Reply::withText('Nejdřív se přijede.')]);
    $texts = array_map(fn (array $entry) => $entry[1]['text'], array_values(array_filter(TradesmanTurns::entries($scene), fn (array $entry) => $entry[0] === 'text_assistant')));

    expect(json_encode($model->prompts()[1]->messages, JSON_UNESCAPED_UNICODE))->toContain(Cyrillic::rebuke('обычně'))
        ->and($texts)->toBe(['Nejdřív se přijede.']);
});

it('odpověď řemeslníkovi, která azbuku nepřepíše ani po stropu vrácených odpovědí, skončí zálohou', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    TradesmanTurns::install();
    $scene = Appointments::scene();
    $model = TradesmanTurns::ask($scene, 'Co děláme zítra?', array_fill(0, TurnLoop::MAX_RETURNED_ANSWERS + 1, Reply::withText('Nejdřív se обычně přijede.')));
    $texts = array_filter(TradesmanTurns::entries($scene), fn (array $entry) => $entry[0] === 'text_assistant');

    expect($model->prompts())->toHaveCount(TurnLoop::MAX_RETURNED_ANSWERS + 1)
        ->and($texts)->toBe([])
        ->and(TradesmanTurns::outbound($scene->company))->toBe(0);
});
