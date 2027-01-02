<?php

use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Internal\ToolStepJournal;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Subjects\Conversation\AnsweredQuestion;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\AnswerCard\Reach\CardInReach;
use App\Domain\Assistant\Tools\AnswerCard\Reach\PresentedCards;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Conversation\Kinds\Erased\ErasedKind;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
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

/** Karta schválení v místnosti scény; s `$turn` ji založil ten tah, s `$follows` vznikla z provedení té karty (bez tahu). */
function reachCard(mixed $test, ?string $turn = null, bool $requiresSignature = false, ?string $follows = null, ?string $owner = null): string
{
    $payload = ['text' => 'Mám paní Tiché napsat, že jsi poptávku dostal?', 'command' => ['type' => 'test_command', 'input' => []]];
    $raise = match (true) {
        $follows !== null => new RaiseProposal('approval', 'room', $test->room, $payload, "proposal:{$follows}:next", followsId: $follows, about: About::card()),
        // Soukromá karta v rozhovoru kolegy: řemeslník scény ji nevidí.
        $owner !== null => new RaiseProposal('approval', ConversationSubject::NAME, $owner, $payload, 'colleague:'.Str::uuid7(), about: About::card()),
        // Vlastní klíč: jeden tah smí v testu založit víc karet.
        default => Proposals::make('approval', $payload, $test->room, $turn === null ? null : 'reach:'.Str::uuid7(), $requiresSignature, turnId: $turn),
    };

    return Proposals::id(Proposals::send($test->company, $raise));
}

/** Předání zákazníka čekající na řemeslníka; zavírá ho jen `close_handoff`, větou přes `answer_card` se na ně neodpovídá. */
function reachHandoff(mixed $test): string
{
    return Proposals::id(Proposals::raise($test->company, 'question', ['kind' => 'handoff', 'reason' => 'no_customer_reply', 'after_input_id' => null, 'last_input_id' => '00000000-0000-4000-8000-000000000002', 'pending_tools' => [], 'customer_notified' => true,
        'discount_options' => [['discount_bp' => 0, 'payable' => 700000, 'currency' => 'CZK', 'tax_note' => 's DPH']]], $test->room));
}

/** Výsledek nástroje tahu `$turn`, který mluvil o čekající kartě `$card`: tatáž už čekala, tah ji nezakládal; s `$raised` ji krok nese jako založenou. */
function reachSpokeOf(mixed $test, string $turn, string $card, bool $raised = false): void
{
    $record = CompanyContext::run($test->company->id, fn () => TurnRecord::query()->whereKey($turn)->firstOrFail()->turn());
    app(ToolStepJournal::class)->recordResult($record, 99, 0, new ToolCall('call_same', 'record_payment', '{}'), (new ToolOutcome('Čeká.', proposalId: $raised ? $card : null))->waitingCard($card), 0);
}

/** Výmaz člověka smazal z rozhovoru, co zapsal tah `$turn`: na místě odpovědi Báry zůstane řádek bez obsahu (`ConversationErasureStep`). */
function reachErased(mixed $test, string $turn): void
{
    // Výmaz běží pod vlastní rolí; test řádek přepíše spojením vlastníka, stejně jako ho `ErasePersonConversationTest` čte.
    $erased = DB::connection(Connections::OWNER)->table('conversation_entries')->where('company_id', $test->company->id)->where('turn_id', $turn)
        ->update(['kind' => ErasedKind::NAME, 'body' => '{}', 'proposal_id' => null, 'step_id' => null]);
    expect($erased)->toBeGreaterThan(0);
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

    // Poslední tah žádnou čekající věc nepředložil: Bára dostane i tenhle fakt a napřed zařídí, na co se ptala.
    expect($refused)->toBe([[CardInReach::notAsked(true), true]])
        ->and($refused[0][0])->toContain(CardInReach::NOTHING_PRESENTED)
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and(TestCommand::$executed)->toBe([])
        // Krok nese kartu, o které Bára mluví, ne jako založenou nebo vyřízenou.
        ->and($step)->toBe([[$card], null, true]);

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

    expect($first)->toBe([[CardInReach::notAsked(true), true], [CardInReach::notAsked(true), true]])
        // Poslední tah předložil jinou kartu: fakt, že žádnou čekající věc nepředložil, tu neplatí.
        ->and($second)->toBe([[CardInReach::notAsked(false), true]])
        ->and($second[0][0])->not->toContain(CardInReach::NOTHING_PRESENTED)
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

    expect($results)->toBe([[CardInReach::notAsked(true), true]])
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
    // U zprávy od systému je karta bez tahu (vznikla z provedení jiné karty): se zprávou bez tahu se nesmí spárovat.
    $card = reachCard($this, $how === 'earlier turn' ? $turn : null, follows: $how === 'system reply' ? (string) Str::uuid7() : null);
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

    expect(reachTurn($this, 'Ano.', reachAnswer($card, 'Ano')))->toBe([[CardInReach::notAsked(true), true]])
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending);
})->with(['stejná sekunda jako odpověď' => ['same second'], 'karta tahu před posledním' => ['earlier turn'], 'starší karta a zpráva od systému' => ['system reply']]);

it('Bára něco předložila a vzápětí přišla nová karta: „Ano.“ nejde zapsat na žádnou z nich, dokud se Bára nedoptá (zakladatel 24. 12. 2026)', function (bool $onNew, bool $asksBoth = false) {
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

    // Bára se doptala na tu, kterou zkusila (odmítnutí bylo poslední), nebo otázkou s id obou: jeho další věta ji vyřídí, druhá čeká dál.
    if ($asksBoth) {
        expect(reachTurn($this, 'Hm?', reachAsk($presented, $arrived))[0][1])->toBeFalse();
    }
    $answered = reachTurn($this, 'Jo, tuhle.', reachAnswer($card, 'Jo, tuhle', 'call_again'));

    expect($answered[0][1])->toBeFalse()
        ->and(Proposals::load($this->company, $card)->status)->not->toBe(ProposalStatus::Pending)
        ->and(Proposals::load($this->company, $onNew ? $presented : $arrived)->status)->toBe(ProposalStatus::Pending);
})->with(['věta na novou kartu' => [true], 'věta na kartu od Báry' => [false], 'otázka „kterou myslíš“ s id obou, věta na novou' => [true, true], 'otázka s id obou, věta na kartu od Báry' => [false, true]]);

it('vedle karty se nepočítá, co už nečeká, a na co se větou neodpovídá', function (string $beside) {
    $this->travel(5)->seconds();
    $card = reachCard($this, reachAskedElsewhere($this));
    $this->travel(1)->seconds();
    if ($beside === 'decided') {
        Proposals::answer($this->company, $this->scene->workerId, reachCard($this), ['decision' => 'decline']);
        Turns::drainEvents();
    } else {
        reachHandoff($this);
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
        ->and($results[0])->toBe($named ? [$results[0][0], false] : [CardInReach::notAsked(true), true])
        ->and(Proposals::load($this->company, $card)->status === ProposalStatus::Pending)->toBe(! $named)
        // Otázka předložila jen kartu, na kterou se ptala.
        ->and(reachTurn($this, 'Ano.', reachAnswer($other, 'Ano', 'call_other')))->toBe([[CardInReach::notAsked($named), true]]);
})->with(['otázka s id karty' => [true], 'otázka jen slovy' => [false]]);

it('bez otázky nástrojem může model zapsat „Ano.“ na kartu z téhož tahu', function (string $reply) {
    TradesmanTurns::ask($this->scene, 'Připrav zprávu pro paní Tichou.', [Reply::withText($reply)]);
    Turns::drainEvents();
    $card = reachCard($this, collect(Turns::all($this->company))->last()->id);

    $answered = reachTurn($this, 'Ano.', reachAnswer($card, 'Ano'));

    expect($answered[0][1])->toBeFalse()
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Answered);
})->with(['souhlas' => ['Mám to tak poslat?'], 'otevřená otázka' => ['Do kdy to mám blokovat?']]);

it('„Ano.“ na jinou otázku tlačítky neschválí kartu ze stejného tahu, další souhlas po doptání na kartu projde', function () {
    $question = Reply::withToolCall(AskForDecisionTool::NAME, [
        'topic_kind' => 'other', 'question' => 'Mám jí poslat i fakturu?', 'options' => ['Ano', 'Ne'],
    ], id: 'call_invoice');
    expect(reachTurn($this, 'Připrav zprávu pro paní Tichou.', $question)[0][1])->toBeFalse();
    $card = reachCard($this, collect(Turns::all($this->company))->last()->id);

    $retry = reachTurn($this, 'Ano.', reachAnswer($card, 'Ano'), reachAsk($card));

    expect($retry[0])->toBe([CardInReach::notAsked(true), true])
        ->and($retry[1][1])->toBeFalse()
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and(TestCommand::$executed)->toBe([]);

    $answered = reachTurn($this, 'Ano.', reachAnswer($card, 'Ano', 'call_again'));

    expect($answered[0][1])->toBeFalse()
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Answered);
});

it('otázka na starší kartu A předloží jen A, i když týž tah založil B', function (bool $onA) {
    $a = reachCard($this);
    expect(reachTurn($this, 'Co ta paní Tichá?', reachAsk($a))[0][1])->toBeFalse();
    $b = reachCard($this, collect(Turns::all($this->company))->last()->id);

    $answer = reachTurn($this, 'Ano.', reachAnswer($onA ? $a : $b, 'Ano'));

    expect($answer[0][1])->toBe(! $onA)
        ->and(Proposals::load($this->company, $a)->status)->toBe($onA ? ProposalStatus::Answered : ProposalStatus::Pending)
        ->and(Proposals::load($this->company, $b)->status)->toBe(ProposalStatus::Pending);
    if (! $onA) {
        expect($answer[0][0])->toBe(CardInReach::notAsked(false));
    }
})->with(['souhlas s A' => [true], 'pokus zapsat souhlas na B' => [false]]);

it('karty položené otázky se čtou ze záznamu odpovědi, bez dotazu do databáze', function (bool $named) {
    $card = reachCard($this);
    reachTurn($this, 'Co ta paní Tichá?', $named ? reachAsk($card) : reachAsk());

    [$presented, $queries] = CompanyContext::run($this->company->id, fn () => UserContext::run($this->scene->workerId, function (): array {
        $reply = app(AnsweredQuestion::class)->lastReplyBefore(now()->addSecond()->toImmutable());
        DB::enableQueryLog();

        return [app(PresentedCards::class)->by($reply), array_column(DB::getQueryLog(), 'query')];
    }));

    expect($presented)->toBe($named ? [$card] : [])
        ->and($queries)->toBe([]);
})->with(['otázka na kartu' => [true], 'otázka na něco jiného' => [false]]);

it('otázka s id, které čekající kartě nepatří, se nepoloží', function () {
    $decided = reachCard($this);
    Proposals::answer($this->company, $this->scene->workerId, $decided, ['decision' => 'decline']);
    Turns::drainEvents();
    BlindFake::knows($decided, 'karta vyřízená ťuknutím: model si její id pamatuje z dřívějšího tahu, mezi čekajícími už není');

    expect(reachTurn($this, 'Co ta paní Tichá?', reachAsk($decided)))->toBe([[AskForDecisionTool::NOT_WAITING, true]]);
});

it('otázka s id karty, kterou řemeslník nevidí, se nepoloží', function () {
    $private = reachCard($this, owner: Proposals::tradesman($this->company));
    BlindFake::knows($private, 'soukromá karta kolegy: model její id zná odjinud, mezi jeho čekajícími není');

    expect(reachTurn($this, 'Co ta paní Tichá?', reachAsk($private)))->toBe([[AskForDecisionTool::NOT_WAITING, true]]);
});

it('Bára se nástrojem zeptala na něco, co kartou není, a vzápětí přišla nová karta: „Ano.“ ji neschválí, dokud se Bára nedoptá (review #2336 kolo 2 S1)', function () {
    $this->travel(5)->seconds();
    expect(reachTurn($this, 'Paní Svobodová asi neví, že dorazím až v deset.', reachAsk())[0][1])->toBeFalse();
    $this->travel(1)->seconds();
    $card = reachCard($this);

    $refused = reachTurn($this, 'Ano.', reachAnswer($card, 'Ano'));
    // Doptala se otázkou s id karty: jeho další věta ji vyřídí.
    reachTurn($this, 'Hm?', reachAsk($card));
    $answered = reachTurn($this, 'Jo, pošli ji.', reachAnswer($card, 'Jo, pošli ji', 'call_again'));

    expect($refused)->toBe([[CardInReach::AFTER_QUESTION, true]])
        ->and($answered[0][1])->toBeFalse()
        ->and(Proposals::load($this->company, $card)->status)->not->toBe(ProposalStatus::Pending);
});

it('Bára se nástrojem zeptala na předání, na které se větou neodpovídá, a vzápětí přišla nová karta: „Ano.“ ji neschválí (review #2383 S2)', function () {
    $this->travel(5)->seconds();
    $handoff = reachHandoff($this);
    $this->travel(1)->seconds();
    expect(reachTurn($this, 'Co ta paní Tichá?', reachAsk($handoff))[0][1])->toBeFalse();
    $this->travel(1)->seconds();
    $card = reachCard($this);

    expect(reachTurn($this, 'Ano.', reachAnswer($card, 'Ano')))->toBe([[CardInReach::AFTER_QUESTION, true]])
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and(TestCommand::$executed)->toBe([]);
});

it('karta, která vznikla z provedení karty vyřízené posledním tahem, je na řadě, i když vznikla bez tahu; karta z provedení jiné karty ne (kolo 2 S3)', function (bool $follows) {
    $this->travel(5)->seconds();
    reachAskedElsewhere($this);
    $this->travel(1)->seconds();
    $parent = reachCard($this);
    expect(reachTurn($this, 'Jo, dej tu slevu.', reachAnswer($parent, 'Jo, dej tu slevu'))[0][1])->toBeFalse();
    // „Poslat nabídku?“ po schválené slevě: vznikne z provedení, bez tahu a ve stejné sekundě jako odpověď Báry.
    $next = reachCard($this, follows: $follows ? $parent : (string) Str::uuid7());

    $results = reachTurn($this, 'Ano, pošli ji.', reachAnswer($next, 'Ano, pošli ji', 'call_next'));

    expect($results[0])->toBe($follows ? [$results[0][0], false] : [CardInReach::notAsked(true), true])
        ->and(Proposals::load($this->company, $next)->status === ProposalStatus::Pending)->toBe(! $follows);
})->with(['navazující karta' => [true], 'karta navazující na jinou kartu' => [false]]);

it('karta z provedení karty, kterou poslední tah jen založil, předložená není: přišla po odpovědi a vedle čeká karta z téhož tahu (kolo 3 L1)', function () {
    $this->travel(5)->seconds();
    $turn = reachAskedElsewhere($this);
    // Tah založil dvě karty; krok s výsledkem nese první jako svou (`proposal_id` = založil, ne vyřídil).
    $first = reachCard($this, $turn);
    $second = reachCard($this, $turn);
    reachSpokeOf($this, $turn, $first, raised: true);
    $this->travel(1)->seconds();
    // Z první karty po odpovědi Báry vznikne navazující (po ťuknutí, bez tahu); druhá čeká dál.
    $next = reachCard($this, follows: $first);

    expect(reachTurn($this, 'Ano.', reachAnswer($next, 'Ano')))->toBe([[CardInReach::NOT_ALONE, true]])
        ->and(Proposals::load($this->company, $next)->status)->toBe(ProposalStatus::Pending)
        ->and(Proposals::load($this->company, $second)->status)->toBe(ProposalStatus::Pending)
        ->and(TestCommand::$executed)->toBe([]);
});

it('místo po smazané odpovědi Báry je její poslední odpověď a nic nepředkládá: „Ano.“ neotevře kartu starší odpovědi ani kartu smazaného tahu (souběh s #2351)', function (bool $ofErasedTurn) {
    $this->travel(5)->seconds();
    $older = reachAskedElsewhere($this);
    $this->travel(2)->seconds();
    $last = reachAskedElsewhere($this);
    // Karta jiného zákazníka výmaz přežije; odpověď tahu, který s vymazaným pracoval, ne.
    $card = reachCard($this, $ofErasedTurn ? $last : $older);
    reachErased($this, $last);

    expect(reachTurn($this, 'Ano.', reachAnswer($card, 'Ano')))->toBe([[CardInReach::notAsked(true), true]])
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and(TestCommand::$executed)->toBe([]);
})->with(['karta, kterou předložila starší odpověď' => [false], 'karta, kterou založil smazaný tah' => [true]]);

it('vedle předložené karty se nepočítá karta, kterou nevidí, ani karta, která přišla až po jeho větě', function (string $beside) {
    $this->travel(5)->seconds();
    $card = reachCard($this, reachAskedElsewhere($this));
    $this->travel(1)->seconds();
    if ($beside === 'private') {
        reachCard($this, owner: Proposals::tradesman($this->company));
    }
    SentenceAnswers::later($this);
    // Nová karta přijde, až když už svou větu napsal: model ji při volání vidí, on na ni odpovídat nemohl.
    $model = TradesmanTurns::ask($this->scene, 'Ano.', [function () use ($beside, $card): Reply {
        if ($beside === 'late') {
            reachCard($this);
        }

        return reachAnswer($card, 'Ano');
    }, Reply::withText('Hotovo.')]);
    Turns::drainEvents();

    expect(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(Proposals::load($this->company, $card)->status)->not->toBe(ProposalStatus::Pending);
})->with(['soukromá karta kolegy' => ['private'], 'karta po jeho větě' => ['late']]);
