<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\TextQuestion\TextQuestion;
use App\Domain\Company\Company;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Rooms\RecordingOutbound;
use Tests\Support\Rules;

/*
 * Hlídač mluví s řemeslníkem (#1157, řádek 1 tabulky #226; zakladatel 3. 11. 2026: „Otázky a oznámení
 * + šablony zákazníkům“), šev 3 s fake modelem nad podnětem místnosti:
 *
 * | Situace | Výsledek |
 * |---|---|
 * | fake model poprvé zavolá `ask_for_decision` nebo `notify_tradesman` | proběhne bez schválení, tah zapíše `acted` |
 * | `notify_tradesman` s prázdným textem | chyba nástroje, nic nevznikne |
 * | stejné oznámení u řemeslníka už čeká | `already_pending` s ID čekajícího, druhé nevznikne; jiný text projde |
 * | oznámení delší než `TextQuestion::MAX_QUESTION_LENGTH` | chyba vstupu nástroje, karta nevznikne |
 * | čeká otázka se zněním X a model pošle oznámení se zněním X | oznámení projde, karty jsou dvě (druh je v otisku) |
 * | tah po `notify_tradesman` spadne a obnoví se | jedna karta, `NOTIFIED`, rozhodnutí `acted` s ID karty |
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

/** Založí podnět `event` k místnosti. */
function watcherCue(Company $company, string $room): void
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
}

/** Myslící tah nad místností s podnětem `event`; vrátí model tahu. @param list<Reply|\Closure(Prompt): Reply> $replies */
function watcherTalks(Company $company, string $room, array $replies): FakeModel
{
    watcherCue($company, $room);
    $model = FakeModel::swap($replies);
    Turns::run($company, $room, AssistantMode::Watcher);

    return $model;
}

/** @return list<Proposal> */
function watcherCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->orderBy('created_at')->get()->all());
}

/** @return list<AssistantDecision> */
function watcherDecisions(Company $company): array
{
    return CompanyContext::run($company->id, fn () => AssistantDecision::query()->get()->all());
}

it('poprvé zavolá otázku nebo oznámení řemeslníkovi: proběhne bez schválení a tah tím rozhodl', function (string $tool, array $input, string $type, array $payload, string $result) {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);

    $model = watcherTalks($company, $room, [Reply::withToolCall($tool, $input, id: 'call_first'), Reply::withText('Hotovo.')]);

    [$card] = watcherCards($company);
    [$decision] = watcherDecisions($company);
    expect(watcherCards($company))->toHaveCount(1)
        ->and($card->type)->toBe($type)
        ->and($card->payload)->toBe($payload)
        ->and($card->status)->toBe(ProposalStatus::Pending)
        ->and($card->subject_id)->toBe($room)
        ->and(ReplyTurns::results($model))->toHaveCount(1)
        ->and(ReplyTurns::results($model)[0][0])->toStartWith($result)
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and($decision->kind)->toBe(DecisionKind::Acted)
        ->and($decision->proposal_id)->toBe($card->id)
        ->and(RecordingOutbound::$sent)->toBe([])
        ->and(Turns::outbound($company, $room))->toBe([]);
})->with([
    'otázka' => [AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Zákazník čeká na termín, nabídnu mu čtvrtek?'], 'question', ['kind' => 'text', 'text' => 'Zákazník čeká na termín, nabídnu mu čtvrtek?', 'topic_kind' => 'other'], AskForDecisionTool::ASKED],
    'oznámení' => [NotifyTradesmanTool::NAME, ['text' => 'Novák pořád nezaplatil zálohu.'], 'notice', ['text' => 'Novák pořád nezaplatil zálohu.'], NotifyTradesmanTool::NOTIFIED],
]);

it('oznámení s prázdným textem: model dostane chybu a řemeslníkovi nic nepřijde', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);

    $model = watcherTalks($company, $room, [Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => '   '], id: 'call_empty'), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(NotifyTradesmanTool::EMPTY)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(watcherCards($company))->toBe([]);
});

it('stejné čekající oznámení se nepošle podruhé (already_pending), jiný text projde (#1157)', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $notify = fn (string $text, string $id) => watcherTalks($company, $room, [Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => $text], id: $id), ReplyTurns::silent()]);

    $notify('Novák pořád nezaplatil zálohu.', 'call_first');
    [$first] = watcherCards($company);
    $again = $notify('Novák pořád nezaplatil zálohu.', 'call_again');
    $other = $notify('Novák poslal zálohu jen napůl.', 'call_other');

    expect(ReplyTurns::results($again)[0][0])->toStartWith(sprintf(NotifyTradesmanTool::ALREADY_PENDING, $first->id))
        ->and(ReplyTurns::results($other)[0][0])->toStartWith(NotifyTradesmanTool::NOTIFIED)
        ->and(array_map(fn (Proposal $card) => $card->payload['text'], watcherCards($company)))->toBe(['Novák pořád nezaplatil zálohu.', 'Novák poslal zálohu jen napůl.']);
});

it('oznámení delší než mez: model dostane chybu vstupu nástroje a karta nevznikne', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $tooLong = str_repeat('a', TextQuestion::MAX_QUESTION_LENGTH + 1);

    $model = watcherTalks($company, $room, [Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => $tooLong], id: 'call_long'), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(ToolInputStep::INVALID_INPUT)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(watcherCards($company))->toBe([]);
});

it('„o ničem mi nedávej vědět“: Bára se dozví, že oznámení je jen v deníku, i když ho pošle podruhé (#2539)', function (string $mode, string $first, string $again) {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    Rules::written($company, 'notify', 'company', $company->id, ['mode' => $mode]);
    $notify = fn (string $id) => ReplyTurns::results(watcherTalks($company, $room, [Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Novák pořád nezaplatil zálohu.'], id: $id), ReplyTurns::silent()]))[0][0];

    $results = [$notify('call_first'), $notify('call_again')];

    expect($results[0])->toStartWith($first)
        ->and($results[1])->toStartWith(sprintf($again, watcherCards($company)[0]->id));
})->with([
    'jen do deníku' => ['log', NotifyTradesmanTool::NOTED, NotifyTradesmanTool::ALREADY_NOTED],
    'potichu v aplikaci' => ['quiet', NotifyTradesmanTool::NOTIFIED, NotifyTradesmanTool::ALREADY_PENDING],
]);

it('čekající otázka se zněním X neblokuje oznámení se zněním X: druh je v otisku, karty jsou dvě (#1157)', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $wording = 'Zákazník čeká na odpověď ohledně čtvrtka.';

    watcherTalks($company, $room, [Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => $wording], id: 'call_ask'), ReplyTurns::silent()]);
    $model = watcherTalks($company, $room, [Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => $wording], id: 'call_notify'), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(NotifyTradesmanTool::NOTIFIED)
        ->and(array_map(fn (Proposal $card) => [$card->type, $card->payload['text']], watcherCards($company)))->toBe([['question', $wording], ['notice', $wording]]);
});

it('tah spadne po oznámení a obnoví se: jedna karta, NOTIFIED a rozhodnutí acted s ID karty (klíč volání se použije znovu)', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    watcherCue($company, $room);
    $model = FakeModel::swap([
        Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Novák pořád nezaplatil zálohu.'], id: 'call_notify'),
        fn () => throw new RuntimeException('Worker spadl po nástroji.'),
        Reply::withText('Hotovo.'),
    ]);

    expect(fn () => Turns::run($company, $room, AssistantMode::Watcher))->toThrow(RuntimeException::class);
    expect(watcherCards($company))->toHaveCount(1);
    Turns::run($company, $room, AssistantMode::Watcher);

    [$card] = watcherCards($company);
    [$decision] = watcherDecisions($company);
    expect(watcherCards($company))->toHaveCount(1)
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(NotifyTradesmanTool::NOTIFIED)
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(watcherDecisions($company))->toHaveCount(1)
        ->and($decision->kind)->toBe(DecisionKind::Acted)
        ->and($decision->proposal_id)->toBe($card->id);
});
