<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WithdrawProposal\WithdrawProposalTool;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\WithdrawnBy;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\TestCommand;

/*
 * Bára vezme zpátky svou kartu (#762): testy přes skutečnou cestu tahu s falešným modelem. Jestli ji
 * vzít zpátky, posoudí model; kód hlídá, čí karta je a kdo ji smí vidět. Tah i konzumenti zapisují
 * mimo transakci testu, proto čistá databáze.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    Proposals::registerTestModules();
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake();
    $this->scene = Appointments::scene();
    withdrawToolDrain();
});

const WITHDRAW_TOOL_CARD = ['text' => 'Přesunout Nováka na středu 9:00?', 'command' => ['type' => 'test_command', 'input' => []]];

function withdrawToolDrain(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/** Karta z tahu `$turnId`, jak ji založí nástroj; vrátí ID. */
function withdrawToolCard(Appointments $scene, string $turnId, string $subjectType = 'room', ?string $subjectId = null): string
{
    $card = Proposals::id(Proposals::send($scene->company, Proposals::make('approval', WITHDRAW_TOOL_CARD, $subjectId ?? Proposals::room($scene->company), subjectType: $subjectType, turnId: $turnId)));
    withdrawToolDrain();

    return $card;
}

/** Doběhlý tah rozhovoru s kolegou `$userId`, bez běhu modelu. */
function withdrawToolColleagueTurn(Appointments $scene, string $userId): string
{
    return Turns::finished($scene->company, AssistantMode::Tradesman, $userId, 'conversation');
}

/** Skutečný doběhlý tah nad jeho pokynem: další tah pak vezme jen to, co přišlo po něm. */
function withdrawToolSpokenTurn(Appointments $scene): string
{
    TradesmanTurns::ask($scene, 'Přesuň Nováka na středu.', [Reply::withText('Navrhnu to.')]);
    withdrawToolDrain();

    return collect(Turns::all($scene->company))->last()->id;
}

/** Karta z tahu rozhovoru s řemeslníkem scény. */
function withdrawToolOwnCard(Appointments $scene): string
{
    return withdrawToolCard($scene, withdrawToolSpokenTurn($scene));
}

/**
 * Řemeslník něco řekne a Bára v tahu zavolá nástroj.
 *
 * @return list<array{0: string, 1: bool}> text a příznak chyby každého výsledku, bez počtu zbývajících volání
 */
function withdrawToolAsk(Appointments $scene, string $proposalId): array
{
    $model = TradesmanTurns::ask($scene, 'Ne, středu ne, dej čtvrtek.', [Reply::withToolCall(WithdrawProposalTool::NAME, ['proposal_id' => $proposalId], id: 'call_withdraw'), Reply::withText('Středu beru zpátky.')]);
    withdrawToolDrain();

    return array_map(fn (array $result) => [explode("\n\n", $result[0])[0], $result[1]], ReplyTurns::results($model));
}

/** Volání nástroje s klíčem prvního volání posledního tahu, jako když obnova tah přehraje. */
function withdrawToolReplay(Appointments $scene, string $proposalId): ToolOutcome
{
    $turn = collect(Turns::all($scene->company))->last();
    $record = CompanyContext::run($scene->company->id, fn () => TurnRecord::query()->findOrFail($turn->id))->turn();
    $run = new ToolRun($record, TurnKey::call($record->id, 1, 0), Actor::assistantFor($scene->company->id, $scene->workerId)->under(VerdictCeiling::explicit()));

    return app(WithdrawProposalTool::class)->run(new ToolCall('call_withdraw', WithdrawProposalTool::NAME, json_encode(['proposal_id' => $proposalId], JSON_THROW_ON_ERROR)), $run);
}

function withdrawToolWaits(Appointments $scene, string $card): bool
{
    return UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, fn () => app(DomainProposals::class)->open()->whereKey($card)->exists()));
}

/** Tahy nad rozhovorem, které čekají ve frontě. */
function withdrawToolQueuedTurns(): int
{
    return Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectType === 'conversation')->count();
}

it('vlastní kartu z téhož rozhovoru Bára stáhne: řemeslník ji už nevidí jako čekající a příkaz se neprovede', function () {
    $card = withdrawToolOwnCard($this->scene);
    expect(withdrawToolWaits($this->scene, $card))->toBeTrue();

    $results = withdrawToolAsk($this->scene, $card);
    $proposal = Proposals::load($this->scene->company, $card);

    expect($results)->toBe([[WithdrawProposalTool::WITHDRAWN, false]])
        ->and($proposal->status)->toBe(ProposalStatus::Withdrawn)
        ->and($proposal->outcome)->toBe(SettlementOutcome::Withdrawn)
        ->and($proposal->answered_by)->toBeNull()
        ->and(withdrawToolWaits($this->scene, $card))->toBeFalse()
        ->and(TestCommand::$executed)->toBe([]);
});

it('fakt `yours` v open_proposals říká totéž, co rozhodne withdraw_proposal: jedna definice původu (review #2153 S1)', function (Closure $turn, bool $yours) {
    $card = withdrawToolCard($this->scene, $turn($this->scene));

    $model = TradesmanTurns::ask($this->scene, 'Ne, středu ne, dej čtvrtek.', [Reply::withToolCall(WithdrawProposalTool::NAME, ['proposal_id' => $card], id: 'call_withdraw'), Reply::withText('Dobře.')]);
    $listed = array_values(array_filter(TradesmanTurns::subject($model->prompts()[0]->system)['conversation']['open_proposals'], fn (array $item) => $item['id'] === $card));
    [[$result, $error]] = ReplyTurns::results($model);

    expect($listed[0]['yours'])->toBe($yours)
        ->and([explode("\n\n", $result)[0], $error])->toBe($yours ? [WithdrawProposalTool::WITHDRAWN, false] : [WithdrawProposalTool::NOT_YOURS, true]);
})->with([
    'věc z tohoto rozhovoru' => [fn (Appointments $scene) => withdrawToolSpokenTurn($scene), true],
    'věc od Hlídače' => [fn (Appointments $scene) => Turns::finished($scene->company, AssistantMode::Watcher), false],
    'věc z rozhovoru kolegy' => [fn (Appointments $scene) => withdrawToolColleagueTurn($scene, Proposals::tradesman($scene->company)), false],
]);

it('kartu `question` z tahu téhož rozhovoru (založenou přímo, ne nástrojem) vezme zpátky stejně jako schvalovací', function () {
    $turnId = withdrawToolSpokenTurn($this->scene);
    $question = Proposals::id(Proposals::send($this->scene->company, Proposals::make('question', ['kind' => 'text', 'text' => 'Středu, nebo čtvrtek?', 'topic_kind' => 'other'], Proposals::room($this->scene->company), turnId: $turnId)));
    withdrawToolDrain();

    expect(withdrawToolAsk($this->scene, $question))->toBe([[WithdrawProposalTool::WITHDRAWN, false]])
        ->and(Proposals::load($this->scene->company, $question)->status)->toBe(ProposalStatus::Withdrawn);
});

it('ID velkými písmeny je tatáž karta', function () {
    $card = withdrawToolOwnCard($this->scene);

    expect(withdrawToolAsk($this->scene, strtoupper($card)))->toBe([[WithdrawProposalTool::WITHDRAWN, false]]);
});

it('stažení je krok v deníku s původem: rozhodnutí brány v tahu a zahozený krok u původního tahu karty', function () {
    $turn = withdrawToolSpokenTurn($this->scene);
    $card = withdrawToolCard($this->scene, $turn);

    withdrawToolAsk($this->scene, $card);
    $step = CompanyContext::run($this->scene->company->id, fn () => DB::table('assistant_steps')->where('proposal_id', $card)->where('kind', 'discarded')->sole());

    expect(Turns::steps($this->scene->company))->toContain('gate_decision:execute')
        ->and($step->turn_id)->toBe($turn)
        ->and($step->deferred_command)->toBeNull();
});

it('stažení navazující tah nespustí, řemeslníkovi nic nenapíše a není to jeho rozhodnutí', function () {
    $card = withdrawToolOwnCard($this->scene);

    withdrawToolAsk($this->scene, $card);

    // Tahy ve frontě jsou jen z jeho dvou zpráv; stažení žádný nepřidalo, do rozhovoru zapsalo jen výsledek od systému (#1717 A3).
    expect(withdrawToolQueuedTurns())->toBe(2)
        ->and(array_column(TradesmanTurns::entries($this->scene), 0))->toBe(['text_user', 'text_assistant', 'proposal_ref', 'text_user', 'text_assistant', 'proposal_outcome'])
        ->and(CompanyContext::run($this->scene->company->id, fn () => app(WithdrawnBy::class)->person($card)))->toBeNull();
});

it('karta od zákazníka zůstane, Bára se dozví, že ji nenavrhovala', function (AssistantMode $mode) {
    $card = withdrawToolCard($this->scene, Turns::finished($this->scene->company, $mode));

    expect(withdrawToolAsk($this->scene, $card))->toBe([[WithdrawProposalTool::NOT_YOURS, true]])
        ->and(Proposals::load($this->scene->company, $card)->status)->toBe(ProposalStatus::Pending)
        // Odmítnutí nese kartu, o které Bára s řemeslníkem mluví: jeho další věta na ni smí odpovědět (`CardInReach`).
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('assistant_turn_steps')->where('tool_name', WithdrawProposalTool::NAME)->where('kind', 'tool_result')->pluck('presented_proposal_ids')->all()))->toBe([json_encode([$card])]);
})->with(['tah customer' => AssistantMode::Customer, 'tah watcher' => AssistantMode::Watcher]);

it('předání ze skutečného tahu zákazníka Bára nestáhne', function () {
    $room = Proposals::room($this->scene->company, '+420602111222');
    FakeModel::swap([Reply::withText('Tohle nevím.'), ReplyTurns::forcedFails()]);
    Turns::run($this->scene->company, $room);
    withdrawToolDrain();
    $handoff = CompanyContext::run($this->scene->company->id, fn () => Proposal::query()->where('subject_id', $room)->where('type', 'question')->sole());

    expect(withdrawToolAsk($this->scene, $handoff->id))->toBe([[WithdrawProposalTool::NOT_YOURS, true]])
        ->and(Proposals::load($this->scene->company, $handoff->id)->status)->toBe(ProposalStatus::Pending);
});

it('karta bez známého tahu zůstane, ta z rozhovoru Báry není', function () {
    $card = withdrawToolCard($this->scene, (string) Str::uuid7());

    expect(withdrawToolAsk($this->scene, $card))->toBe([[WithdrawProposalTool::NOT_YOURS, true]])
        ->and(Proposals::load($this->scene->company, $card)->status)->toBe(ProposalStatus::Pending);
});

it('karta, která v žádném tahu nevznikla, zůstane, Bára ji nenavrhovala', function () {
    $company = $this->scene->company;
    $card = Proposals::id(Proposals::send($company, new RaiseProposal('approval', 'room', Proposals::room($company), WITHDRAW_TOOL_CARD, (string) Str::uuid7(), about: About::card())));
    withdrawToolDrain();

    expect(Proposals::load($company, $card)->turn_id)->toBeNull()
        ->and(withdrawToolAsk($this->scene, $card))->toBe([[WithdrawProposalTool::NOT_YOURS, true]])
        ->and(Proposals::load($company, $card)->status)->toBe(ProposalStatus::Pending);
});

it('firemní karta z rozhovoru kolegy zůstane, Bára ji nenavrhovala tady', function () {
    $colleague = Proposals::tradesman($this->scene->company);
    $card = withdrawToolCard($this->scene, withdrawToolColleagueTurn($this->scene, $colleague));

    expect(withdrawToolAsk($this->scene, $card))->toBe([[WithdrawProposalTool::NOT_YOURS, true]])
        ->and(Proposals::load($this->scene->company, $card)->status)->toBe(ProposalStatus::Pending);
});

it('soukromá karta kolegy je pro Báru jako neexistující, i když už je rozhodnutá', function (bool $decided) {
    $colleague = Proposals::tradesman($this->scene->company);
    $card = withdrawToolCard($this->scene, withdrawToolColleagueTurn($this->scene, $colleague), 'conversation', $colleague);
    if ($decided) {
        Proposals::answer($this->scene->company, $colleague, $card, ['decision' => 'decline']);
    }
    $before = Proposals::load($this->scene->company, $card)->status;
    BlindFake::knows($card, 'test chyby: soukromá karta kolegy, kterou model nemá odkud znát; fake ji posílá schválně a nástroj má říct, že tu není');

    expect(withdrawToolAsk($this->scene, $card))->toBe([[WithdrawProposalTool::NOT_FOUND, true]])
        ->and(Proposals::load($this->scene->company, $card)->status)->toBe($before);
})->with(['čeká' => false, 'rozhodnutá' => true]);

it('ID z jiné firmy, neznámé ID i nesmysl dopadnou stejně: tohle tu není', function () {
    $other = Companies::create('Cizí firma');
    $foreign = Proposals::question($other, Proposals::room($other, '+420602333444'));

    foreach ([$foreign, (string) Str::uuid7(), 'streda'] as $id) {
        BlindFake::knows($id, 'test chyby: karta cizí firmy, neznámé id nebo nesmysl; fake je posílá schválně a nástroj má říct, že tu nejsou');
        expect(withdrawToolAsk($this->scene, $id))->toBe([[WithdrawProposalTool::NOT_FOUND, true]]);
    }
    expect(Proposals::load($other, $foreign)->status)->toBe(ProposalStatus::Pending);
});

it('kartu, o které už rozhodl, Bára nestáhne a dozví se to', function () {
    $card = withdrawToolOwnCard($this->scene);
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['decision' => 'decline']);
    withdrawToolDrain();

    expect(withdrawToolAsk($this->scene, $card))->toBe([[WithdrawProposalTool::ALREADY_DECIDED, true]])
        ->and(Proposals::load($this->scene->company, $card)->status)->toBe(ProposalStatus::Answered);
});

it('dvakrát zpátky nejde, podruhé se dozví, že už je to vzaté', function () {
    $card = withdrawToolOwnCard($this->scene);
    withdrawToolAsk($this->scene, $card);

    expect(withdrawToolAsk($this->scene, $card))->toBe([[WithdrawProposalTool::ALREADY_WITHDRAWN, true]])
        ->and(People::events($this->scene->company, 'proposal.withdrawn'))->toHaveCount(1);
});

it('kartu s nabídkou zrušení Bára nestáhne, rozhoduje on', function () {
    $card = withdrawToolOwnCard($this->scene);
    $this->travel(25)->hours();
    Proposals::followUp();
    expect(Proposals::load($this->scene->company, $card)->status)->toBe(ProposalStatus::CancelOffered);

    expect(withdrawToolAsk($this->scene, $card))->toBe([[WithdrawProposalTool::HIS_CALL_NOW, true]])
        ->and(Proposals::load($this->scene->company, $card)->status)->toBe(ProposalStatus::CancelOffered);
});

it('obnovený tah po stažení: stejná věta, žádná chyba a žádný druhý zápis', function () {
    $card = withdrawToolOwnCard($this->scene);
    withdrawToolAsk($this->scene, $card);
    $version = Proposals::load($this->scene->company, $card)->version;

    $outcome = withdrawToolReplay($this->scene, $card);
    withdrawToolDrain();

    expect($outcome->text)->toBe(WithdrawProposalTool::WITHDRAWN)
        ->and($outcome->isError)->toBeFalse()
        ->and($outcome->actionInvocationId)->not->toBeNull()
        ->and(Proposals::load($this->scene->company, $card)->version)->toBe($version)
        ->and(People::events($this->scene->company, 'proposal.withdrawn'))->toHaveCount(1);
});

it('schéma má jen proposal_id: důvod stažení se nikam neukládá', function () {
    $schema = json_decode(app(WithdrawProposalTool::class)->definition()->parametersSchema, true, flags: JSON_THROW_ON_ERROR);

    expect(array_keys($schema['properties']))->toBe(['proposal_id'])
        ->and($schema['required'])->toBe(['proposal_id']);
});
