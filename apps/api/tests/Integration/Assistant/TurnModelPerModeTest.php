<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Usage;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Tools\StaySilent\StaySilentTool;
use Illuminate\Support\Str;
use Tests\Support\Assistant\LookupTool;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\CompanySpends;
use Tests\Support\ModelCallRecords;
use Tests\Support\Rooms;

/*
 * Model tahu podle režimu (zakladatel 3. 12. 2026: „prepni na sonnet“): režim s vlastním modelem
 * (`ai.modes.<režim>.model`, `AI_<REŽIM>_MODEL`) volá v tahu ten model, ostatní režimy a volání stranou
 * zůstávají na `ai.model`. Záznam volání a útrata firmy nesou model, který opravdu běžel.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => Turns::repairInserts());

const TURN_MODEL_PHONE = '+420777123456';

/** Zákaznický tah a po něm tah watcher v téže místnosti; vrátí záznamy volání jako [režim, model]. */
function turnModelPerModeRun(): array
{
    $a = Companies::create('Hájek podlahy');
    // Kurz pro převod útraty na koruny jako v SpendByTurnModeTest; bez něj tah watcher neproběhne.
    CompanySpends::rate((string) $a->today()->firstOfMonth()->previous(), 20_000);
    $room = (string) Rooms::sms($a, TURN_MODEL_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([
        Reply::withText('Předám to.', new Usage(inputTokens: 1000)),
        ReplyTurns::forcedFails(),
        Reply::withToolCall(StaySilentTool::NAME, ['reason' => 'nothing_new'], id: 'call_silent', usage: new Usage(inputTokens: 500)),
    ]);

    Turns::run($a, $room);
    CompanyActions::run($a, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $a->today()));
    Turns::run($a, $room, AssistantMode::Watcher);

    return [$a, ModelCallRecords::all()->map(fn (object $call) => [json_decode($call->request, true)['mode'], $call->model])->all()];
}

it('režim s vlastním modelem volá v tahu ten model, záznam i útrata ho nesou; ostatní režimy jdou na výchozí', function () {
    config(['ai.modes.customer.model' => 'claude-sonnet-5-5']);

    [$a, $calls] = turnModelPerModeRun();

    // Sonnet: 1000 × 2 = 2000 µUSD zákazník; Haiku: 500 × 0,10 = 50 µUSD watcher.
    expect($calls)->toBe([['customer', 'claude-sonnet-5-5'], ['customer', 'claude-sonnet-5-5'], ['watcher', 'claude-haiku-5-5']])
        ->and(CompanySpends::of($a)->pluck('cost_microusd', 'mode')->all())->toBe(['customer' => 2000, 'watcher' => 50]);
});

it('bez vlastního modelu režimu jde každý tah na `ai.model` jako dřív', function () {
    [, $calls] = turnModelPerModeRun();

    expect($calls)->toBe([['customer', 'claude-haiku-5-5'], ['customer', 'claude-haiku-5-5'], ['watcher', 'claude-haiku-5-5']]);
});

it('kontrola tvrzení (volání stranou) zůstává na výchozím modelu, i když má zákazník vlastní', function () {
    config(['ai.modes.customer.model' => 'claude-sonnet-5-5']);
    FakeModel::swap([Reply::withText('{"checked":[]}')]);
    $a = Companies::create('Hájek instalatérství');

    app(ClaimCheck::class)->findings($a->id, CustomerReplyCheck::NAME, ['reply' => 'Přijedeme.', 'claims' => [], 'facts' => []]);

    expect(ModelCallRecords::all()->sole()->model)->toBe('claude-haiku-5-5');
});

it('tah obnovený po pádu pokračuje na modelu svého režimu', function () {
    config(['ai.modes.customer.model' => 'claude-sonnet-5-5']);
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, TURN_MODEL_PHONE, 'Kape mi baterie.')->roomId;
    $model = FakeModel::swap([
        Reply::withToolCall('lookup', [], id: 'call_lookup'),
        Reply::withText('Předám to.'),
        ...ReplyTurns::forcedFailsFor(AssistantMode::Customer),
    ]);
    LookupTool::$crashes = 1;
    expect(fn () => Turns::run($a, $room))->toThrow(RuntimeException::class);

    Turns::run($a, $room);

    expect($model->remaining())->toBe(0)
        ->and(ModelCallRecords::all()->pluck('model')->unique()->values()->all())->toBe(['claude-sonnet-5-5'])
        ->and(ModelCallRecords::all())->toHaveCount(3);
});
