<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Gate\CardCap\CardCapStep;
use App\Domain\Assistant\Modes\Watcher\Cards\DailyCards;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Company\Company;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;

/*
 * Denní strop karet Hlídače (#248), šev 2 a 3 s fake modelem. Zakladatel 18. 11. 2026: „Denní strop karet,
 * např. 5 (Recommended)“, zbytek jde do večerní porady. Karta = návrh z myslícího tahu, oznámení ne.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | dnes 5 karet Hlídače, přijde událost | podnět se sloučí do večerní porady |
 * | dnes 4 karty Hlídače | podnět čeká na tah |
 * | 5 oznámení, karty z tahu řemeslníka, karty ze včerejška | do stropu se nepočítají, podnět čeká |
 * | tah puštěný pod stropem se zeptá dvakrát a pak oznámí, strop 1 | první otázka vznikne, druhou brána odmítne, oznámení projde |
 * | na plném stropu se ptá Bára v rozhovoru s řemeslníkem | karta vznikne |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    $this->company = Companies::create('Hájek podlahy');
    $this->room = ReplyTurns::room($this->company);
});

/** Karta `$type` založená tahem v režimu `$mode`. */
function capCard(Company $company, string $room, AssistantMode $mode, string $type = 'question'): void
{
    $payload = $type === 'question' ? ['kind' => 'text', 'text' => 'Mám Novákovi nabídnout čtvrtek? '.Str::random(6)] : ['text' => 'Novák nezaplatil. '.Str::random(6)];
    Proposals::send($company, Proposals::make($type, $payload, $room, turnId: Turns::finished($company, $mode, $room)));
}

/** Podnět `event` k místnosti; vrátí ho po strážích. */
function capEvent(Company $company, string $room): AssistantCue
{
    $id = CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'))->data['cue_id'];

    return CompanyContext::run($company->id, fn () => AssistantCue::query()->findOrFail($id));
}

/** @return list<Proposal> */
function capCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->orderBy('created_at')->get()->all());
}

it('dnes 5 karet Hlídače: další podnět se sloučí do večerní porady', function () {
    foreach (range(1, 5) as $_) {
        capCard($this->company, $this->room, AssistantMode::Watcher);
    }

    $cue = capEvent($this->company, $this->room);
    $briefing = CompanyContext::run($this->company->id, fn () => AssistantCue::query()->findOrFail($cue->merged_into));

    expect(DailyCards::cap())->toBe(5)
        ->and($cue->status)->toBe(CueStatus::Merged)
        ->and($briefing->kind)->toBe(CueKind::Clock)
        ->and($briefing->source_ref)->toBe('briefing:evening:2026-11-09');
});

it('dnes 4 karty Hlídače: podnět čeká na tah', function () {
    foreach (range(1, 4) as $_) {
        capCard($this->company, $this->room, AssistantMode::Watcher);
    }

    expect(capEvent($this->company, $this->room)->status)->toBe(CueStatus::Pending);
});

it('oznámení, karty z tahu řemeslníka a včerejší karty se do stropu nepočítají', function () {
    $this->travelTo(Appointments::at('2026-11-08 23:30'));
    foreach (range(1, 5) as $_) {
        capCard($this->company, $this->room, AssistantMode::Watcher);
    }
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    foreach (range(1, 5) as $_) {
        capCard($this->company, $this->room, AssistantMode::Watcher, 'notice');
        capCard($this->company, $this->room, AssistantMode::Tradesman);
    }

    expect(capEvent($this->company, $this->room)->status)->toBe(CueStatus::Pending)
        ->and(CompanyContext::run($this->company->id, fn () => app(DailyCards::class)->on($this->company->today())))->toBe(0);
});

it('tah puštěný pod stropem se zeptá dvakrát: druhou otázku brána odmítne, oznámení projde', function () {
    Config::set('assistant.cues.company_daily_cards', 1);
    capEvent($this->company, $this->room);
    $model = FakeModel::swap([
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Nabídnu Novákovi čtvrtek?'], id: 'call_first'),
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'work_date', 'question' => 'Kdy začneš u Nováků?'], id: 'call_second'),
        Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Novák pořád nezaplatil zálohu.'], id: 'call_notice'),
        ReplyTurns::silent(),
    ]);
    Turns::run($this->company, $this->room, AssistantMode::Watcher);
    $results = ReplyTurns::results($model);

    expect(array_map(fn (Proposal $card) => $card->type, capCards($this->company)))->toBe(['question', 'notice'])
        ->and($results[0][0])->toStartWith(AskForDecisionTool::ASKED)
        ->and($results[1][0])->toStartWith(CardCapStep::FULL)
        ->and($results[1][1])->toBeTrue()
        ->and($results[2][0])->toStartWith(NotifyTradesmanTool::NOTIFIED);
});

it('na plném stropu se ptá Bára v rozhovoru s řemeslníkem: karta vznikne', function () {
    Config::set('assistant.cues.company_daily_cards', 0);
    $scene = Appointments::scene();
    $model = TradesmanTurns::ask($scene, 'Zeptej se mě na čtvrtek.', [
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Platí čtvrtek u Nováků?'], id: 'call_ask'),
        Reply::withText('Zeptala jsem se.'),
    ]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(AskForDecisionTool::ASKED)
        ->and(array_map(fn (Proposal $card) => $card->type, capCards($scene->company)))->toBe(['question']);
});
