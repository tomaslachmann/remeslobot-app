<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Spending\MonthlySpend;
use App\Domain\Ai\Usage;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\StructuredTurns;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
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

/**
 * Prompt tahu Hlídače nad místností `$room`, jak ho skládá kontext tahu.
 * TODO(#1093): až tah watcher začne z podnětů, pustit místo toho skutečný tah.
 */
function watcherTurnPrompt(Company $company, string $room): Prompt
{
    return CompanyContext::run($company->id, function () use ($company, $room): Prompt {
        $subject = app(TurnSubjects::class)->get(RoomTurnSubject::NAME);
        $inputs = $subject->inputs($room, app(TurnModes::class)->of(AssistantMode::Customer)->sources(), null, resume: true);
        $turn = new AssistantTurn((string) Str::uuid7(), $company->id, AssistantMode::Watcher, RoomTurnSubject::NAME, $room, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());

        return app(TurnContext::class)->build($turn, $subject, $inputs);
    });
}

it('útrata tahu watcher je oddělená od tahu zákazníka téže firmy a dne; měsíční útrata sčítá všechny režimy', function () {
    $a = Companies::create('Hájek podlahy');
    config(['ai.model' => 'claude-sonnet-5-5']);
    // 1 Kč řemeslníka dnes a kurz 20 Kč/USD: 50 000 µUSD.
    CompanySpends::spentToday($a, 1);
    $room = (string) Rooms::sms($a, '+420777123456', 'Kape mi baterie.')->roomId;
    FakeModel::swap([
        Reply::withText('Předám to.', new Usage(inputTokens: 1000)),
        ReplyTurns::forcedFails(),
        Reply::withText('Nic nedělám.', new Usage(inputTokens: 500)),
    ]);

    Turns::run($a, $room);
    callModelFor($a, watcherTurnPrompt($a, $room));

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
