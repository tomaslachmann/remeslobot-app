<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\AnswerCard\Reach\CardInReach;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\SentenceAnswers;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Proposals\TestCommand;

/*
 * Věta jde zapsat jen na kartu, která je v rozhovoru na řadě (`CardInReach`, ADR 0049 zásada 6: kód hlídá hranice). Živá
 * zkouška #2311 (kolo 2): Bára se zeptala jen v odpovědi „Mám jí poslat…?“ o jedné zákaznici, řemeslník řekl „Ano.“ a model
 * ho zapsal na čekající kartu o jiné zákaznici, kterou mezitím založil Hlídač. Kterou kartu myslí, tu dál volí model (fake);
 * test hlídá, co kód dovolí. „Teď“ je pondělí 9. 11. 2026 10:00 a hodiny stojí, čas posouvá test.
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

/** Volání `answer_card`, které kartu `$card` schvaluje jeho slovy `$said`. */
function reachApprove(string $card, string $said, string $id = 'call_answer'): Reply
{
    return Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => $said, 'answer' => ['decision' => 'approve']], id: $id);
}

/** Bára v rozhovoru odpoví otázkou o jiné věci; vrátí ID tahu, který odpověď napsal. */
function reachAskedElsewhere(mixed $test): string
{
    TradesmanTurns::ask($test->scene, 'Paní Svobodová asi neví, že k ní v pondělí dorazím až v deset.', [Reply::withText('Mám jí napsat, že v pondělí přijedeš v deset místo v osm?')]);
    Turns::drainEvents();

    return collect(Turns::all($test->company))->last()->id;
}

it('„Ano.“ na otázku z Bářiny odpovědi neschválí starší kartu o něčem jiném; po Bářině dotazu na tu kartu ji jeho další věta schválí', function () {
    // Kartu z místnosti (bez tahu rozhovoru) založil někdo jiný dřív, než Bára naposledy odpověděla.
    $card = Proposals::approval($this->company, $this->room, text: 'Mám paní Tiché napsat, že jsi poptávku dostal?');
    $this->travel(2)->seconds();
    reachAskedElsewhere($this);

    $refused = SentenceAnswers::turn($this, $this->scene, 'Ano.', reachApprove($card, 'Ano'));
    $step = CompanyContext::run($this->company->id, fn () => DB::table('assistant_turn_steps')->where('kind', 'tool_result')->where('tool_name', AnswerCardTool::NAME)->sole());

    expect($refused)->toBe([[CardInReach::NOT_ASKED, true]])
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and(TestCommand::$executed)->toBe([])
        ->and($step->proposal_id)->toBe($card)
        ->and($step->is_error)->toBeTrue();

    // Tah, který pokus odmítl, s kartou jednal: Bára se na ni zeptala a jeho další věta je odpověď na ni.
    $answered = SentenceAnswers::turn($this, $this->scene, 'Jo, tu taky pošli.', reachApprove($card, 'Jo, tu taky pošli', 'call_again'));

    expect($answered[0][1])->toBeFalse()
        ->and(Proposals::load($this->company, $card)->status)->not->toBe(ProposalStatus::Pending);
});

it('karta je na řadě, když vznikla až po poslední Bářině odpovědi, nebo ji založil tah, který tu odpověď napsal', function (bool $fromLastTurn) {
    $this->travel(5)->seconds();
    $turn = reachAskedElsewhere($this);
    // Karta z posledního tahu vznikla dřív než jeho odpověď; cizí karta přišla až po ní.
    $this->travel($fromLastTurn ? -3 : 1)->seconds();
    $card = Proposals::id(Proposals::send($this->company, Proposals::make('approval', ['text' => 'Poslat Novákovi potvrzení?', 'command' => ['type' => 'test_command', 'input' => []]], $this->room, turnId: $fromLastTurn ? $turn : null)));
    $this->travel($fromLastTurn ? 4 : 1)->seconds();

    $results = SentenceAnswers::turn($this, $this->scene, 'Ano.', reachApprove($card, 'Ano'));

    expect($results[0][1])->toBeFalse()
        ->and(Proposals::load($this->company, $card)->status)->not->toBe(ProposalStatus::Pending);
})->with(['karta posledního tahu' => [true], 'karta, která přišla po odpovědi' => [false]]);
