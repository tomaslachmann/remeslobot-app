<?php

use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Internal\ToolStepJournal;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\AnswerCard\Reach\CardInReach;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\SentenceAnswers;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversations;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Proposals\TestCommand;

/*
 * Věta jde zapsat jen na kartu, která je v rozhovoru na řadě (`CardInReach`, ADR 0049 zásada 6: kód hlídá hranice). Živá
 * zkouška #2311 (kolo 2): Bára se zeptala jen v odpovědi „Mám jí poslat…?“ o jedné zákaznici, řemeslník řekl „Ano.“ a model
 * ho zapsal na čekající kartu o jiné zákaznici, kterou mezitím založil Hlídač. Kterou kartu myslí, tu dál volí model (fake);
 * test hlídá, co kód dovolí. Na řadě je karta, kterou předložil poslední tah Báry, nebo karta, která přišla až po její
 * poslední odpovědi; když čeká něco z obojího, není jasné, na co odpovídá (zakladatel 24. 12. 2026). „Teď“ je pondělí 9. 11. 2026 10:00 a hodiny stojí, čas posouvá test.
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    Proposals::registerTestModules();
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    app(EventConsumers::class)->run();
    $this->company = $this->scene->company;
    $this->room = HoldTurns::room($this->scene);
    TestCommand::$executed = [];
});

/** Volání `answer_card` na kartu `$card` jeho slovy `$said` s odpovědí `$answer`. */
function reachAnswer(string $card, string $said, string $id = 'call_answer', array $answer = ['decision' => 'approve']): Reply
{
    return Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => $said, 'answer' => $answer], id: $id);
}

/**
 * Řemeslník napíše `$text` (aspoň sekundu po všem, co bylo), Bára zavolá `$calls` po sobě a krátce odpoví.
 *
 * @return list<array{0: string, 1: bool}> výsledky nástrojů bez řádku o zbylých voláních
 */
function reachTurn(mixed $test, string $text, Reply ...$calls): array
{
    SentenceAnswers::later($test);
    $model = TradesmanTurns::ask($test->scene, $text, [...$calls, Reply::withText('Hotovo.')]);
    Turns::drainEvents();
    reachRaw(ReplyTurns::results($model));

    return array_map(fn (array $result) => [explode("\n\n", $result[0])[0], $result[1]], reachRaw());
}

/**
 * Celé výsledky nástrojů posledního tahu z {@see reachTurn()}, i s fakty za prvním odstavcem.
 *
 * @param  list<array{0: string, 1: bool}>|null  $set
 * @return list<array{0: string, 1: bool}>
 */
function reachRaw(?array $set = null): array
{
    static $raw = [];
    $raw = $set ?? $raw;

    return $raw;
}

/** Otázka v odpovědi Báry (`ask_for_decision`), která se ptá na čekající karty `$cards` (žádná = otázka jen slovy). */
function reachAsk(string ...$cards): Reply
{
    return Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Mám paní Tiché napsat, že jsi poptávku dostal?', 'options' => ['Ano, pošli ji', 'Ne'], ...($cards === [] ? [] : ['proposal_ids' => array_values($cards)])], id: 'call_ask');
}

/** Bára v rozhovoru odpoví otázkou o jiné věci; vrátí ID tahu, který odpověď napsal. */
function reachAskedElsewhere(mixed $test): string
{
    TradesmanTurns::ask($test->scene, 'Paní Svobodová asi neví, že k ní v pondělí dorazím až v deset.', [Reply::withText('Mám jí napsat, že v pondělí přijedeš v deset místo v osm?')]);
    Turns::drainEvents();

    return collect(Turns::all($test->company))->last()->id;
}

/** Karta schválení v místnosti scény; s `$turn` ji založil ten tah. */
function reachCard(mixed $test, ?string $turn = null, bool $requiresSignature = false): string
{
    return Proposals::id(Proposals::send($test->company, Proposals::make('approval', ['text' => 'Mám paní Tiché napsat, že jsi poptávku dostal?', 'command' => ['type' => 'test_command', 'input' => []]], $test->room, requiresSignature: $requiresSignature, turnId: $turn)));
}

/** Výsledek nástroje tahu `$turn`, který mluvil o čekající kartě `$card`: tatáž už čekala, tah ji nezakládal. */
function reachSpokeOf(mixed $test, string $turn, string $card): void
{
    $record = CompanyContext::run($test->company->id, fn () => TurnRecord::query()->whereKey($turn)->firstOrFail()->turn());
    app(ToolStepJournal::class)->recordResult($record, 99, 0, new ToolCall('call_same', 'record_payment', '{}'), (new ToolOutcome('Čeká.'))->waitingCard($card), 0);
}

/** @return list<array{0: list<string>|null, 1: string|null, 2: bool}> kroky s výsledkem `answer_card`: předložené karty, karta kroku, chyba */
function reachSteps(mixed $test): array
{
    return CompanyContext::run($test->company->id, fn () => DB::table('assistant_turn_steps')->where('kind', 'tool_result')->where('tool_name', AnswerCardTool::NAME)->orderBy('created_at')->orderBy('seq')->get()
        ->map(fn (object $step): array => [$step->presented_proposal_ids === null ? null : json_decode($step->presented_proposal_ids, true), $step->proposal_id, (bool) $step->is_error])->all());
}

it('„Ano.“ na otázku z Bářiny odpovědi neschválí starší kartu o něčem jiném; když se Bára hned doptá na tu kartu, jeho další věta ji schválí', function () {
    // Kartu z místnosti (bez tahu rozhovoru) založil někdo jiný dřív, než Bára naposledy odpověděla.
    $card = reachCard($this);
    $this->travel(2)->seconds();
    reachAskedElsewhere($this);

    $refused = reachTurn($this, 'Ano.', reachAnswer($card, 'Ano'));
    [$step] = reachSteps($this);

    expect($refused)->toBe([[CardInReach::NOT_ASKED, true]])
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and(TestCommand::$executed)->toBe([])
        // Krok nese kartu, o které Bára mluví, ne jako založenou nebo vyřízenou.
        ->and($step)->toBe([[$card], null, true])
        // Poslední tah žádnou čekající věc nepředložil: Bára dostane fakt, že nejspíš odpovídá na její poslední odpověď.
        ->and(reachRaw()[0][0])->toContain(CardInReach::ANSWERS_LAST_REPLY);

    // Odmítnutí bylo to poslední, co tah nástroji udělal: Bára se jen doptala a jeho další věta je odpověď na kartu.
    $answered = reachTurn($this, 'Jo, tu taky pošli.', reachAnswer($card, 'Jo, tu taky pošli', 'call_again'));

    expect($answered[0][1])->toBeFalse()
        ->and(Proposals::load($this->company, $card)->status)->not->toBe(ProposalStatus::Pending);
});

it('odmítnutý pokus kartu neotevře, když Bára po něm v tahu zkusila ještě něco jiného (review #2336 S1)', function () {
    $card = reachCard($this);
    $other = reachCard($this);
    $this->travel(2)->seconds();
    reachAskedElsewhere($this);

    // Po odmítnutí Bára nástrojem zkusí jinou věc a pak se zeptá jen textem: na co, kód neví. Otevřená je nejvýš ta poslední.
    $first = reachTurn($this, 'Ano.', reachAnswer($card, 'Ano', 'call_card'), reachAnswer($other, 'Ano', 'call_other'));
    $second = reachTurn($this, 'Ano.', reachAnswer($card, 'Ano', 'call_again'));

    expect($first)->toBe([[CardInReach::NOT_ASKED, true], [CardInReach::NOT_ASKED, true]])
        ->and($second)->toBe([[CardInReach::NOT_ASKED, true]])
        // Poslední tah předložil jinou kartu: fakt „nejspíš odpovídá na tvou poslední odpověď“ tu neplatí.
        ->and(reachRaw()[0][0])->not->toContain(CardInReach::ANSWERS_LAST_REPLY)
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and(Proposals::load($this->company, $other)->status)->toBe(ProposalStatus::Pending)
        ->and(TestCommand::$executed)->toBe([]);
});

it('starší kartu neotevře souhlas, odmítnutí ani souhlas s podpisem: nic se nezapíše a telefon podpis nenabídne', function (array $answer, bool $requiresSignature) {
    $card = reachCard($this, requiresSignature: $requiresSignature);
    $this->travel(2)->seconds();
    reachAskedElsewhere($this);

    $results = reachTurn($this, 'Tak jo.', reachAnswer($card, 'Tak jo', answer: $answer));
    $after = Proposals::load($this->company, $card);

    expect($results)->toBe([[CardInReach::NOT_ASKED, true]])
        ->and($after->status)->toBe(ProposalStatus::Pending)
        ->and($after->answer)->toBeNull()
        ->and($after->signatureRequest())->toBeNull();
})->with(['odmítnutí' => [['decision' => 'decline'], false], 'souhlas s podpisem' => [['decision' => 'approve'], true]]);

it('karta je na řadě, když ji předložil poslední tah Báry, nebo když přišla až po její poslední odpovědi', function (string $how) {
    $this->travel(5)->seconds();
    $turn = reachAskedElsewhere($this);
    // Cizí karta přišla až po odpovědi; karta z posledního tahu a karta, o které ten tah jen mluvil, jsou ze stejné sekundy jako odpověď.
    $this->travel($how === 'arrived' ? 1 : 0)->seconds();
    $card = reachCard($this, $how === 'raised' ? $turn : null);
    if ($how === 'spoken') {
        reachSpokeOf($this, $turn, $card);
    }

    $results = reachTurn($this, 'Ano.', reachAnswer($card, 'Ano'));

    expect($results[0][1])->toBeFalse()
        ->and(Proposals::load($this->company, $card)->status)->not->toBe(ProposalStatus::Pending);
})->with(['kartu založil poslední tah' => ['raised'], 'tatáž karta už čekala a poslední tah o ní mluvil (review #2336 S2)' => ['spoken'], 'karta přišla po odpovědi' => ['arrived']]);

it('na řadě není karta ze stejné sekundy jako odpověď, karta tahu před posledním ani starší karta po zprávě od systému', function (string $how) {
    $this->travel(5)->seconds();
    $turn = reachAskedElsewhere($this);
    $card = reachCard($this, $how === 'earlier turn' ? $turn : null);
    if ($how === 'earlier turn') {
        // Mezi kartou a jeho větou se mluvilo o něčem jiném: poslední odpověď napsal jiný tah.
        $this->travel(2)->seconds();
        reachAskedElsewhere($this);
    }
    if ($how === 'system reply') {
        // Zpráva bez tahu (od systému) nic nepředkládá; karta bez tahu se s ní nesmí spárovat.
        $this->travel(2)->seconds();
        Conversations::assistantText($this->company, $this->scene->workerId, 'Tento měsíc máš vyčerpáno 80 % zpráv.');
    }

    expect(reachTurn($this, 'Ano.', reachAnswer($card, 'Ano')))->toBe([[CardInReach::NOT_ASKED, true]])
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending);
})->with(['stejná sekunda jako odpověď' => ['same second'], 'karta tahu před posledním' => ['earlier turn'], 'starší karta a zpráva od systému' => ['system reply']]);

it('Bára něco předložila a vzápětí přišla nová karta: „Ano.“ nejde zapsat na žádnou z nich, dokud se Bára nedoptá (zakladatel 24. 12. 2026)', function (bool $onNew) {
    $this->travel(5)->seconds();
    $presented = reachCard($this, reachAskedElsewhere($this));
    $this->travel(1)->seconds();
    $arrived = reachCard($this);
    $card = $onNew ? $arrived : $presented;

    $refused = reachTurn($this, 'Ano.', reachAnswer($card, 'Ano'));

    expect($refused)->toBe([[CardInReach::NOT_ALONE, true]])
        ->and(Proposals::load($this->company, $presented)->status)->toBe(ProposalStatus::Pending)
        ->and(Proposals::load($this->company, $arrived)->status)->toBe(ProposalStatus::Pending)
        ->and(TestCommand::$executed)->toBe([]);

    // Bára se doptala na tu, kterou zkusila: jeho další věta ji vyřídí, druhá čeká dál.
    $answered = reachTurn($this, 'Jo, tuhle.', reachAnswer($card, 'Jo, tuhle', 'call_again'));

    expect($answered[0][1])->toBeFalse()
        ->and(Proposals::load($this->company, $card)->status)->not->toBe(ProposalStatus::Pending)
        ->and(Proposals::load($this->company, $onNew ? $presented : $arrived)->status)->toBe(ProposalStatus::Pending);
})->with(['věta na novou kartu' => [true], 'věta na kartu od Báry' => [false]]);

it('vedle karty se nepočítá, co už nečeká, a na co se větou neodpovídá', function (string $beside) {
    $this->travel(5)->seconds();
    $card = reachCard($this, reachAskedElsewhere($this));
    $this->travel(1)->seconds();
    if ($beside === 'decided') {
        Proposals::answer($this->company, $this->scene->workerId, reachCard($this), ['decision' => 'decline']);
        Turns::drainEvents();
    } else {
        // Předání zavírá jen `close_handoff`, větou přes `answer_card` se na ně neodpovídá.
        Proposals::raise($this->company, 'question', ['kind' => 'handoff', 'reason' => 'no_customer_reply', 'after_input_id' => null, 'last_input_id' => '00000000-0000-4000-8000-000000000002', 'pending_tools' => [], 'customer_notified' => true,
            'discount_options' => [['discount_bp' => 0, 'payable' => 700000, 'currency' => 'CZK', 'tax_note' => 's DPH']]], $this->room);
    }

    $results = reachTurn($this, 'Ano.', reachAnswer($card, 'Ano'));

    expect($results[0][1])->toBeFalse()
        ->and(Proposals::load($this->company, $card)->status)->not->toBe(ProposalStatus::Pending);
})->with(['nová karta už vyřízená ťuknutím' => ['decided'], 'nové předání od zákazníka' => ['handoff']]);

it('odpověď, kterou karta nenabízí, kartu z řady nevyřadí: Bára se doptá a jeho další věta projde (review #2336 S2)', function () {
    $this->travel(5)->seconds();
    reachAskedElsewhere($this);
    $this->travel(1)->seconds();
    $card = reachCard($this);

    $invalid = reachTurn($this, 'Jo, pošli to podepsané.', reachAnswer($card, 'Jo, pošli to podepsané', answer: ['decision' => 'approve', 'signature' => 'podvrh']));
    $answered = reachTurn($this, 'Prostě ano.', reachAnswer($card, 'Prostě ano', 'call_again'));

    expect($invalid)->toBe([[AnswerCardTool::INVALID_ANSWER, true]])
        ->and(reachSteps($this)[0][0])->toBe([$card])
        ->and($answered[0][1])->toBeFalse()
        ->and(Proposals::load($this->company, $card)->status)->not->toBe(ProposalStatus::Pending);
});

it('Bára se na starší kartu zeptá otázkou s jejím id: jeho odpověď se zapíše napoprvé; otázka jen slovy kartu nepředloží (živé přehrání #2336)', function (bool $named) {
    $card = reachCard($this);
    $other = reachCard($this);
    $this->travel(2)->seconds();
    reachAskedElsewhere($this);

    $asked = reachTurn($this, 'Co ta paní Tichá?', $named ? reachAsk($card) : reachAsk());
    $results = reachTurn($this, 'Ano, pošli ji', reachAnswer($card, 'Ano, pošli ji'));

    expect($asked[0][1])->toBeFalse()
        ->and($results[0])->toBe($named ? [$results[0][0], false] : [CardInReach::NOT_ASKED, true])
        ->and(Proposals::load($this->company, $card)->status === ProposalStatus::Pending)->toBe(! $named)
        // Otázka předložila jen kartu, na kterou se ptala.
        ->and(reachTurn($this, 'Ano.', reachAnswer($other, 'Ano', 'call_other')))->toBe([[CardInReach::NOT_ASKED, true]]);
})->with(['otázka s id karty' => [true], 'otázka jen slovy' => [false]]);

it('otázka s id, které čekající kartě nepatří, se nepoloží', function () {
    $decided = reachCard($this);
    Proposals::answer($this->company, $this->scene->workerId, $decided, ['decision' => 'decline']);
    Turns::drainEvents();
    BlindFake::knows($decided, 'karta vyřízená ťuknutím: model si její id pamatuje z dřívějšího tahu, mezi čekajícími už není');

    expect(reachTurn($this, 'Co ta paní Tichá?', reachAsk($decided)))->toBe([[AskForDecisionTool::NOT_WAITING, true]]);
});
