<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Rada a vysoká pojistka Hlídače místo stropu 4 volání (#1272, rozhodnutí zakladatele 21. 11. 2026: „B: peníze +
 * opakování“), šev 3 s fake modelem nad podnětem místnosti:
 *
 * | Situace | Výsledek |
 * |---|---|
 * | myslící tah udělá oznámení, dvě otázky a čtyři čtení (7 volání, jako porada) | žádné volání se neodmítne, tah skončí rozhodnutím `acted` |
 * | výsledky po 5. volání | jen zbývající počet, bez nátlaku |
 * | výsledky od 6. volání | připomínka o dokončení zamyšlení rozhodnutím, ne o odpovědi zákazníkovi |
 * | instrukce režimu v promptu tahu | věta o radě 6 a pojistce 20, bez slova o zákazníkovi; „co se nevejde, se ztratí“ platí až na pojistce |
 * | připomínka zákazníka | čísla ve správném pořadí (za sebou, obvyklých, zbývá) |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
});

it('tah s oznámením, dvěma otázkami a čtením nad 4 volání doběhne a rada tlačí k rozhodnutí', function () {
    $company = Companies::create('Hájek podlahy');
    $room = (string) Rooms::sms($company, '+420777123456', 'Kape mi baterie.')->roomId;
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    $read = fn (int $n) => Reply::withToolCall(ListRecordsTool::NAME, ['kind' => 'people', 'limit' => $n], id: "call_read_{$n}");
    $model = FakeModel::swap([
        Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Dnes nic nehoří.'], id: 'call_overview'),
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'work_date', 'question' => 'Mám Novákovým nabídnout čtvrtek?'], id: 'call_ask_1'),
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'discount', 'question' => 'Dáme Svobodovi slevu?'], id: 'call_ask_2'),
        ...array_map($read, range(1, 4)),
        Reply::withText('Hotovo.'),
    ]);

    Turns::run($company, $room, AssistantMode::Watcher);

    $results = array_column(ReplyTurns::results($model), 0);
    $mode = app(TurnModes::class)->of(AssistantMode::Watcher);
    $decisions = CompanyContext::run($company->id, fn () => AssistantDecision::query()->get()->all());
    expect($results)->toHaveCount(7)
        ->and(array_filter($results, fn (string $text) => str_contains($text, 'Dokonči zamyšlení')))->toHaveCount(2)
        ->and($results[4])->not->toContain('Dokonči zamyšlení')->toContain('zbývá volání nástrojů: 15')
        ->and($results[5])->toContain('máš za sebou 6 volání nástrojů, obvyklých je 6, do pojistky zbývá 14')->not->toContain('zákazníkovi')
        ->and($results[6])->toContain('máš za sebou 7 volání nástrojů, obvyklých je 6, do pojistky zbývá 13')
        ->and($model->prompts()[0]->stablePrefix[1]->text)->toContain($mode->toolCallNotice())
        ->and($mode->toolCallNotice())->not->toContain('zákazník')
        ->and(array_column(ReplyTurns::results($model), 1))->toBe(array_fill(0, 7, false))
        ->and($mode->toolCallAdvice())->toBe(6)
        ->and($mode->toolCallLimit())->toBe(20)
        ->and($mode->toolCallNotice())->toContain('Obvykle ti na zamyšlení stačí 6 volání', 'Při 20 voláních')
        ->and($decisions)->toHaveCount(1)
        ->and($decisions[0]->kind)->toBe(DecisionKind::Acted)
        ->and(CompanyContext::run($company->id, fn () => Proposal::query()->count()))->toBe(3)
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('připomínka zákazníka nese čísla ve správném pořadí a nemluví o rozhodnutí Hlídače', function () {
    $mode = app(TurnModes::class)->of(AssistantMode::Customer);

    expect($mode->toolCallReminder(7, 13))->toContain('máš za sebou 7 volání nástrojů, obvyklých je 5, do pojistky zbývá 13', 'odpověz zákazníkovi')
        ->and($mode->toolCallReminder(7, 13))->not->toContain('rozhodnutím');
});
