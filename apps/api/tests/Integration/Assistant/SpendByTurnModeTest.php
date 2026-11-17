<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Spending\MonthlySpend;
use App\Domain\Ai\Usage;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\StructuredTurns;
use App\Domain\Assistant\Tools\StaySilent\StaySilentTool;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\CompanySpends;
use Tests\Support\ModelCallRecords;
use Tests\Support\Rooms;

/*
 * Útrata po režimech tahu (#1135), šev 3 s fake modelem za portem: tah nese svůj režim v kanonickém
 * požadavku (hodnotu dává modul režimu), záznam volání ho drží a útrata téže firmy a dne se rozpadne
 * po režimech. Měsíční útrata, ze které počítají stropy, je dál součet přes všechny režimy.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Turns::registerTestModules());

it('útrata tahu watcher je oddělená od tahu zákazníka téže firmy a dne; měsíční útrata sčítá všechny režimy', function () {
    $a = Companies::create('Hájek podlahy');
    config(['ai.model' => 'claude-sonnet-5-5']);
    // 1 Kč řemeslníka dnes a kurz 20 Kč/USD: 50 000 µUSD.
    CompanySpends::spentToday($a, 1);
    $room = (string) Rooms::sms($a, '+420777123456', 'Kape mi baterie.')->roomId;
    FakeModel::swap([
        Reply::withText('Předám to.', new Usage(inputTokens: 1000)),
        ReplyTurns::forcedFails(),
        Reply::withToolCall(StaySilentTool::NAME, ['reason' => 'nothing_new'], id: 'call_silent', usage: new Usage(inputTokens: 500)),
    ]);

    Turns::run($a, $room);
    CompanyActions::run($a, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $a->today()));
    Turns::run($a, $room, AssistantMode::Watcher);

    $recorded = ModelCallRecords::all()->map(fn (object $call) => json_decode($call->request, true)['mode'])->all();
    $monthly = CompanyContext::run($a->id, fn () => app(MonthlySpend::class)->hellers($a->id, $a->today()));

    // Sonnet: 1000 × 2 = 2000 µUSD zákazník, 500 × 2 = 1000 µUSD watcher; vynucená odpověď je bez usage.
    expect($recorded)->toBe(['customer', 'customer', 'watcher'])
        ->and(CompanySpends::of($a)->pluck('cost_microusd', 'mode')->all())->toBe(['customer' => 2000, 'tradesman' => 50_000, 'watcher' => 1000])
        // 53 000 µUSD při 20 Kč/USD = 1,06 Kč.
        ->and($monthly)->toBe(106);
});

it('tah se strukturovanou odpovědí nese režim svého modulu (diktát)', function () {
    $prompt = app(StructuredTurns::class)->prompt(AssistantMode::Dictation, 'Firma: Hájek podlahy.', 'Krystalizuj.', 'Pokládka v pondělí.', new OutputSchema('slots', '{"type":"object"}'));

    expect($prompt->mode)->toBe(AssistantMode::Dictation->value);
});
