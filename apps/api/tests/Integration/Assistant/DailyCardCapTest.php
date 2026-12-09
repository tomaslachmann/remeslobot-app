<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cards\Actions\DeferCardToBriefing;
use App\Domain\Assistant\Modes\Watcher\Cards\DailyCardCap;
use App\Domain\Assistant\Modes\Watcher\Cards\DailyCards;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Briefings\Briefings;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Actions\RestoreProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\TurnCardCap;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\AppProcess;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;

/*
 * Denní strop karet Hlídače (#248), šev 2 a 3 s fake modelem. Zakladatel 18. 11. 2026: „Denní strop karet,
 * např. 5 (Recommended)“, zbytek jde do večerní porady. Strop hlídá místo, kde karta vzniká (rozhodnutí
 * orchestrátora 22. 11. 2026): karta = návrh druhu `DecisionCardType` z myslícího tahu, oznámení ne.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | dnes 5 karet Hlídače, myšlení chce šestou | karta nevznikne s textem stropu, podnět subjektu se sloučí do večerní porady |
 * | schválení z myslícího tahu na plném stropu | nevznikne, jako otázka |
 * | nástupce a obnovená otázka na plném stropu | vzniknou, strop zůstane 5 |
 * | dnes 4 karty Hlídače | pátá vznikne |
 * | 5 oznámení, karty z tahu řemeslníka, karty ze včerejška | do stropu se nepočítají |
 * | strop 1, karta ve 23:50 a v 0:30 Prahy (= 23:30 UTC předchozího dne) | 0:30 patří do nového dne firmy |
 * | tah na plném stropu | proběhne: podnět vezme, otázku strop odmítne, oznámení projde |
 * | tah pod stropem se zeptá dvakrát, strop 1 | první otázka vznikne, druhou strop odmítne |
 * | porada na plném stropu | otázku strop odmítne, oznámení projde, věc dostane další večerní porada |
 * | odmítnutá karta, pak večerní porada | porada ji má ve vstupech s `merged_from` |
 * | dva souběžné tahy na 4 kartách | skončí na 5, druhý dostane odmítnutí stropu |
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

/**
 * Karta `$type` založená tahem `$turnId` (výchozí je nový doběhlý tah v režimu `$mode`).
 *
 * @param  array<string, mixed>|null  $payload
 */
function capCard(Company $company, string $room, AssistantMode $mode = AssistantMode::Watcher, string $type = 'question', ?string $turnId = null, ?array $payload = null): Result
{
    $payload ??= $type === 'question' ? ['kind' => 'text', 'text' => 'Mám Novákovi nabídnout čtvrtek? '.Str::random(6)] : ['text' => 'Novák nezaplatil. '.Str::random(6)];

    return Proposals::send($company, Proposals::make($type, $payload, $room, turnId: $turnId ?? Turns::finished($company, $mode, $room)));
}

/** `$count` karet Hlídače, které vzniknou. */
function capCards(Company $company, string $room, int $count): void
{
    foreach (range(1, $count) as $_) {
        expect(capCard($company, $room)->ok())->toBeTrue();
    }
}

/** Podnět `event` k místnosti. */
function capEvent(Company $company, string $room): string
{
    return (string) CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->today()))->data['cue_id'];
}

function cardCapCue(Company $company, string $id): AssistantCue
{
    return CompanyContext::run($company->id, fn () => AssistantCue::query()->findOrFail($id));
}

/** Podněty odmítnutých karet (zdroj `card_cap:…`). @return list<AssistantCue> */
function capOverflows(Company $company): array
{
    return CompanyContext::run($company->id, fn () => AssistantCue::query()->where('source_ref', 'like', DailyCardCap::NAME.':%')->get()->all());
}

/** Zdroj porady, do které se podnět sloučil. */
function capBriefingOf(Company $company, AssistantCue $cue): string
{
    return cardCapCue($company, (string) $cue->merged_into)->source_ref;
}

/** @return list<string> druhy návrhů firmy v pořadí vzniku */
function capTypes(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->orderBy('created_at')->orderBy('id')->pluck('type')->all());
}

function capOn(Company $company, string $date): int
{
    return CompanyContext::run($company->id, fn () => app(DailyCards::class)->on(LocalDate::fromString($date)));
}

/** Fake model: otázka řemeslníkovi, oznámení, ticho. */
function capAskThenNotify(): FakeModel
{
    return FakeModel::swap([
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Nabídnu Novákovi čtvrtek?'], id: 'call_ask'),
        Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Novák pořád nezaplatil zálohu.'], id: 'call_notice'),
        ReplyTurns::silent(),
    ]);
}

const CAP_REFUSED = 'Otázku nešlo položit: '.DailyCardCap::FULL;

it('dnes 5 karet Hlídače: šestá nevznikne a věc dostane večerní porada', function () {
    capCards($this->company, $this->room, 5);
    $turn = Turns::finished($this->company, AssistantMode::Watcher, $this->room);

    $refused = capCard($this->company, $this->room, turnId: $turn);
    $overflows = capOverflows($this->company);

    expect(DailyCards::cap())->toBe(5)
        ->and($refused->rejectionCode(''))->toBe(TurnCardCap::CODE)
        ->and($refused->reason)->toBe(DailyCardCap::FULL)
        ->and(capTypes($this->company))->toHaveCount(5)
        ->and($overflows)->toHaveCount(1)
        ->and($overflows[0]->source_ref)->toBe(DeferCardToBriefing::sourceRef($turn))
        ->and([$overflows[0]->kind, $overflows[0]->subject_type, $overflows[0]->subject_id])->toBe([CueKind::Revisit, 'room', $this->room])
        ->and($overflows[0]->status)->toBe(CueStatus::Merged)
        ->and(capBriefingOf($this->company, $overflows[0]))->toBe('briefing:evening:2026-11-09')
        ->and(array_map(fn (array $event) => $event['payload']['guard'], CompanyActions::events($this->company, 'assistant.cue_updated')))->toBe([DailyCardCap::NAME]);
});

it('schválení z myslícího tahu je karta: na plném stropu nevznikne', function () {
    Proposals::registerTestModules();
    capCards($this->company, $this->room, 5);

    $refused = capCard($this->company, $this->room, type: ApprovalType::NAME, payload: ['text' => 'Poslat Novákovi odpověď?', 'command' => ['type' => 'test_command', 'input' => []]]);

    expect($refused->rejectionCode(''))->toBe(TurnCardCap::CODE)
        ->and(capTypes($this->company))->not->toContain(ApprovalType::NAME)
        ->and(capOverflows($this->company))->toHaveCount(1);
});

it('nástupce a obnovená otázka na plném stropu vzniknou a kartu nepřidají', function () {
    capCards($this->company, $this->room, 4);
    $turn = Turns::finished($this->company, AssistantMode::Watcher, $this->room);
    $original = Proposals::id(capCard($this->company, $this->room, turnId: $turn, payload: ['kind' => 'text', 'text' => 'Kdy můžeš k Novákům?', 'options' => ['zítra', 'v pátek']]));
    $replacement = Proposals::make('question', ['kind' => 'text', 'text' => 'Kdy můžeš k Novákům? Spěchá to.', 'options' => ['zítra']], $this->room, key: 'test:supersede:'.$turn, turnId: $turn);
    $actor = Actor::assistant($this->company->id);

    $superseded = app(DomainProposals::class)->supersede($actor, $original, $replacement);
    $successor = Proposals::id($superseded);
    expect(app(DomainProposals::class)->withdraw($actor, $successor, 'test:withdraw:'.$successor)->ok())->toBeTrue();
    $restored = CompanyActions::run($this->company, new RestoreProposal($original, $successor, $successor));

    expect($superseded->ok())->toBeTrue()
        ->and($restored->ok())->toBeTrue()
        ->and(capOn($this->company, '2026-11-09'))->toBe(5)
        ->and(capOverflows($this->company))->toBe([]);
});

it('dnes 4 karty Hlídače: pátá vznikne', function () {
    capCards($this->company, $this->room, 4);

    expect(capCard($this->company, $this->room)->ok())->toBeTrue()
        ->and(capOverflows($this->company))->toBe([]);
});

it('oznámení, karty z tahu řemeslníka a včerejší karty se do stropu nepočítají', function () {
    $this->travelTo(Appointments::at('2026-11-08 23:30'));
    capCards($this->company, $this->room, 5);
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    foreach (range(1, 5) as $_) {
        capCard($this->company, $this->room, type: 'notice');
        capCard($this->company, $this->room, AssistantMode::Tradesman);
    }

    expect(capOn($this->company, '2026-11-09'))->toBe(0)
        ->and(capCard($this->company, $this->room)->ok())->toBeTrue();
});

it('den stropu je den firmy: karta v 0:30 Prahy patří do nového dne, i když je v UTC ještě předchozí', function () {
    Config::set('assistant.cards.company_daily', 1);
    $this->travelTo(Appointments::at('2026-11-08 23:50'));
    $late = capCard($this->company, $this->room);
    $this->travelTo(Appointments::at('2026-11-09 00:30'));
    $early = capCard($this->company, $this->room);
    $over = capCard($this->company, $this->room);

    expect(now()->utc()->toDateString())->toBe('2026-11-08')
        ->and([$late->ok(), $early->ok(), $over->rejectionCode('')])->toBe([true, true, TurnCardCap::CODE])
        ->and(capOn($this->company, '2026-11-08'))->toBe(1)
        ->and(capOn($this->company, '2026-11-09'))->toBe(1);
});

it('tah na plném stropu proběhne: podnět vezme, otázku strop odmítne, oznámení projde', function () {
    capCards($this->company, $this->room, 5);
    $event = capEvent($this->company, $this->room);
    $model = capAskThenNotify();

    Turns::run($this->company, $this->room, AssistantMode::Watcher);
    $results = ReplyTurns::results($model);

    expect(cardCapCue($this->company, $event)->status)->toBe(CueStatus::Thought)
        ->and($results[0][0])->toStartWith(CAP_REFUSED)
        ->and($results[0][1])->toBeTrue()
        ->and($results[1][0])->toStartWith(NotifyTradesmanTool::NOTIFIED)
        ->and($results[1][1])->toBeFalse()
        ->and(array_count_values(capTypes($this->company)))->toBe(['question' => 5, 'notice' => 1])
        ->and(capBriefingOf($this->company, capOverflows($this->company)[0]))->toBe('briefing:evening:2026-11-09');
});

it('tah pod stropem se zeptá dvakrát: druhou otázku strop odmítne', function () {
    Config::set('assistant.cards.company_daily', 1);
    capEvent($this->company, $this->room);
    $model = FakeModel::swap([
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Nabídnu Novákovi čtvrtek?'], id: 'call_first'),
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'work_date', 'question' => 'Kdy začneš u Nováků?'], id: 'call_second'),
        ReplyTurns::silent(),
    ]);

    Turns::run($this->company, $this->room, AssistantMode::Watcher);
    $results = ReplyTurns::results($model);

    expect(capTypes($this->company))->toBe(['question'])
        ->and($results[0][0])->toStartWith(AskForDecisionTool::ASKED)
        ->and($results[1][0])->toStartWith(CAP_REFUSED)
        ->and(capOverflows($this->company))->toHaveCount(1);
});

it('porada na plném stropu: otázku strop odmítne, oznámení projde a věc dostane další večerní porada', function () {
    Companies::addMember($this->company, Companies::user());
    capCards($this->company, $this->room, 5);
    $this->travelTo(Appointments::at('2026-11-09 18:05'));
    $record = CompanyContext::run($this->company->id, fn () => app(Briefings::class)->forToday(now()->toImmutable())[0]);
    CompanyActions::run($this->company, $record);
    $model = capAskThenNotify();

    app(AssistantTurns::class)->run($this->company->id, CueSubject::COMPANY, $this->company->id, AssistantMode::Watcher);
    $results = ReplyTurns::results($model);
    $overflows = capOverflows($this->company);

    expect($record->sourceRef)->toBe('briefing:evening:2026-11-09')
        ->and($results[0][0])->toStartWith(CAP_REFUSED)
        ->and($results[1][0])->toStartWith(NotifyTradesmanTool::NOTIFIED)
        ->and([$overflows[0]->subject_type, $overflows[0]->subject_id])->toBe([CueSubject::COMPANY, $this->company->id])
        ->and(capBriefingOf($this->company, $overflows[0]))->toBe('briefing:evening:2026-11-10');
});

it('odmítnutou kartu má večerní porada ve vstupech s merged_from', function () {
    Companies::addMember($this->company, Companies::user());
    capCards($this->company, $this->room, 5);
    capCard($this->company, $this->room);
    $this->travelTo(Appointments::at('2026-11-09 18:01'));
    $model = FakeModel::swap([ReplyTurns::silent()]);

    app(AssistantTurns::class)->run($this->company->id, CueSubject::COMPANY, $this->company->id, AssistantMode::Watcher);
    $inputs = json_decode(Turns::inputsOf($model->prompts()[0]), true);

    expect(array_column($inputs, 'kind'))->toBe(['revisit', 'clock'])
        ->and($inputs[0]['merged_from'])->toBe(['subject_type' => 'room', 'subject_id' => $this->room]);
});

// Zámek stropu (review #1324, S1): dva tahy čekají na zámek firmy; po uvolnění druhý spočítá kartu prvního.
it('dva souběžné tahy na 4 kartách skončí na 5 kartách', function () {
    capCards($this->company, $this->room, 4);
    $turns = [Turns::finished($this->company, AssistantMode::Watcher, $this->room), Turns::finished($this->company, AssistantMode::Watcher, $this->room)];
    $owner = DB::connection(Connections::OWNER);
    $key = TransactionLock::key('watcher_daily_cards', $this->company->id);
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);
    try {
        // Podproces má vlastní hodiny: „teď“ testu mu jde v argumentu.
        $processes = array_map(fn (string $turn) => AppProcess::start(<<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'card_cap_lock_test'");
            Carbon\Carbon::setTestNow(Carbon\Carbon::parse($argv[4]));
            Carbon\CarbonImmutable::setTestNow(Carbon\CarbonImmutable::parse($argv[4]));
            $result = app(App\Domain\Proposals\Proposals::class)->raise(
                App\Domain\Actions\Actor::assistant($argv[1]),
                new App\Domain\Proposals\Actions\RaiseProposal('question', 'room', $argv[2], ['kind' => 'text', 'text' => 'Souběžná otázka '.$argv[3]], App\Domain\Proposals\TurnKey::call($argv[3], 1, 0), turnId: $argv[3]),
            );
            echo $result->ok() ? 'ok' : $result->rejectionCode('none');
            PHP, [$this->company->id, $this->room, $turn, now()->toIso8601ZuluString('microsecond')]), $turns);
        AppProcess::waitUntilBlocked('card_cap_lock_test', 2, $processes);
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
    }
    $outcomes = array_map(function ($process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));

        return trim($process->getOutput());
    }, $processes);
    sort($outcomes);

    expect($outcomes)->toBe([TurnCardCap::CODE, 'ok'])
        ->and(capOn($this->company, '2026-11-09'))->toBe(5)
        ->and(capOverflows($this->company))->toHaveCount(1);
});

it('na plném stropu založí Bára kartu v rozhovoru s řemeslníkem: karta vznikne', function () {
    Config::set('assistant.cards.company_daily', 0);
    $scene = Appointments::scene();
    // Otázka v rozhovoru kartu nezakládá (#1816), kartu tu založí dohoda.
    $model = TradesmanTurns::ask($scene, 'Ráno mi nevolej.', [
        Reply::withToolCall(ProposeRuleTool::NAME, ['kind' => 'free', 'sentence' => 'Ráno nevolej.', 'scope' => 'company', 'about_price_or_discount' => false], id: 'call_rule'),
        Reply::withText('Máš to na kartě.'),
    ]);

    expect(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(capTypes($scene->company))->toBe(['approval']);
});
