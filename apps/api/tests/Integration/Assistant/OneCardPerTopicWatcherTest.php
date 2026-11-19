<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\TextQuestion\OneCardPerTopic;
use App\Domain\Company\Company;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;

/*
 * Scénář 11 ze zkoušky fáze 2 (#1181, komentář z 19. 11.), šev 3: Hlídač se vrací do místnosti, kde k termínu čeká
 * karta `appointment_request` i textová otázka téhož tématu, a `ask_for_decision` k témuž termínu nezaloží třetí
 * kartu. Model téma určil v nástroji (`topic_kind`), kód hlídá jedinečnost.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | čeká karta termínu i otázka `work_date`, Hlídač se zeptá na `work_date` | model dostane ID čekající karty, karet zůstanou dvě |
 * | totéž, jen čeká karta termínu | totéž |
 * | Hlídač se zeptá na jiné téma | otázka vznikne |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    Proposals::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
});

/** @return array{Company, string, list<string>} firma, místnost a ID karet, které v ní čekají */
function watcherRoomWithCards(bool $withQuestion): array
{
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $cards = [Proposals::id(Proposals::raise($company, 'question', ['kind' => 'appointment_request', 'appointment_id' => '00000000-0000-4000-8000-000000000001', 'version' => 1], $room))];
    if ($withQuestion) {
        $cards[] = Proposals::id(Proposals::raise($company, 'question', ['kind' => 'text', 'text' => 'Máš ten termín volný a chceš ho potvrdit?', DecisionTopic::FIELD => DecisionTopic::WORK_DATE], $room));
    }

    return [$company, $room, $cards];
}

/** Myslící tah Hlídače nad místností, ve kterém model zavolá `ask_for_decision` s `$input`; vrátí model. */
function watcherReturns(Company $company, string $room, array $input): FakeModel
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([Reply::withToolCall(AskForDecisionTool::NAME, $input, id: 'call_ask'), ReplyTurns::silent()]);
    Turns::run($company, $room, AssistantMode::Watcher);

    return $model;
}

/** @return list<string> ID karet firmy */
function watcherCardIds(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->where('type', 'question')->orderBy('created_at')->orderBy('id')->pluck('id')->all());
}

it('čeká karta termínu i otázka k témuž termínu: Hlídač třetí kartu nezaloží', function (bool $withQuestion) {
    [$company, $room, $cards] = watcherRoomWithCards($withQuestion);

    $model = watcherReturns($company, $room, ['question' => 'Zákazník navrhuje pondělí 10:00. Máš ten termín volný?', DecisionTopic::FIELD => DecisionTopic::WORK_DATE]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(sprintf(OneCardPerTopic::ALREADY_DECIDING, $cards[0], ''))
        ->and(watcherCardIds($company))->toBe($cards);
})->with([
    'karta termínu a otázka' => [true],
    'jen karta termínu' => [false],
]);

it('Hlídač se zeptá na jiné téma: otázka vedle karet termínu vznikne', function () {
    [$company, $room, $cards] = watcherRoomWithCards(true);

    watcherReturns($company, $room, ['question' => 'Dáš zákazníkovi slevu?', DecisionTopic::FIELD => DecisionTopic::DISCOUNT]);

    expect(watcherCardIds($company))->toHaveCount(3)
        ->and(array_slice(watcherCardIds($company), 0, 2))->toBe($cards);
});
