<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\RepeatedCalls\RepeatedCallGuard;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\ProposePersonMerge\ProposePersonMergeTool;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\RecordPayment\RecordPaymentTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WithdrawProposal\WithdrawProposalTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Assistant\WaitingStep\WaitingStepNote;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Značka paměti podle důvodu a id čekající karty ve výsledku (#1714, audit jádra B5). Karta ke schválení se v paměti
 * přehrává jen vstupem (#1685): značka u ní neradí „zavolej nástroj znovu“ (to by u zápisu zopakovalo kartu), ale říká,
 * že stav se mohl změnit a zjišťuje se čtením. Výsledek, který se nevešel, má značku jako dřív (`ToolMemoryBlockTest`).
 * Odvozený fake: odpověď čte id a značku z promptu. „Teď“ je pondělí 23. 11. 2026 10:00, druhá zpráva přijde v 10:04.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | `propose_rule` založí kartu | výsledek nese její id; `withdraw_proposal` s tím id ji v témže tahu stáhne |
 * | další zpráva, v paměti je volání, které kartu založilo | řádek se vstupem, značkou „nepřehrává se, stav zjisti čtením, zápis neopakuj“ a větou s id karty, ne „zavolej znovu“; Bára kartu nezakládá znovu a stáhne ji podle id z paměti |
 * | karta už nečeká | `withdraw_proposal` s id z paměti vrátí chybu |
 * | věta o čekajícím kroku s id | je na konci výsledku čekající karty (nová, táž čekající, obnovený tah), chyba a výsledek bez karty ji nemají; do otisku opakovaných volání nejde |
 * | karta zprávy zákazníkovi (paměť přehrává celý výsledek) | další zpráva ji má v paměti i s větou o čekajícím kroku a id (review #2153 S3) |
 */

uses(CleanDatabase::class);

const CARD_MARKER_RULE = ['about_price_or_discount' => false, 'kind' => 'free', 'sentence' => 'Nabídky urguj po pěti dnech.', 'scope' => 'company'];

beforeEach(function () {
    TradesmanTurns::install();
    TimeTravel::to($this, '2026-11-23 10:00');
    $this->scene = Appointments::scene();
    Turns::drainEvents();

    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [AgreeRuleCommand::NAME])
        ->orderBy('created_at')->get(['id', 'status'])->map(fn (object $card) => (array) $card)->all());
    // Výsledek posledního volání nástroje z promptu, tak jak ho model dostal (s větou o id karty).
    $this->lastResult = function (Prompt $prompt): string {
        foreach (array_reverse($prompt->messages) as $message) {
            foreach ($message->content as $block) {
                if ($block instanceof ToolResult) {
                    return $block->content;
                }
            }
        }

        return '';
    };
});

afterEach(fn () => Turns::repairInserts());

it('výsledek čekající karty nese její id: Bára ji v témže tahu stáhne přes withdraw_proposal', function () {
    ToolMemories::say($this->scene, 'Nabídky mi urguj až po pěti dnech.', Reply::withToolCall(ProposeRuleTool::NAME, CARD_MARKER_RULE), function (Prompt $prompt): Reply {
        $result = ($this->lastResult)($prompt);
        preg_match('~'.str_replace('%s', '([0-9a-f-]{36})', preg_quote(ToolOutcome::CARD_ID, '~')).'~u', $result, $id);
        expect($id)->not->toBe([], 'Výsledek nenese id karty.');

        return Reply::withToolCall(WithdrawProposalTool::NAME, ['proposal_id' => $id[1]]);
    });

    $cards = ($this->cards)();
    expect($cards)->toHaveCount(1)
        ->and($cards[0]['status'])->toBe('withdrawn');
});

it('další zpráva: paměť u volání, které založilo kartu, nese značku „nepřehrává se, zjisti čtením, zápis neopakuj“; karta se nezakládá znovu', function () {
    ToolMemories::say($this->scene, 'Nabídky mi urguj až po pěti dnech.', Reply::withToolCall(ProposeRuleTool::NAME, CARD_MARKER_RULE));
    TimeTravel::to($this, '2026-11-23 10:04');

    $remembered = null;
    ToolMemories::say($this->scene, 'A to platí i pro malé zakázky?', function (Prompt $prompt) use (&$remembered): Reply {
        $remembered = ToolMemories::remembered($prompt, ProposeRuleTool::NAME);

        return Reply::withText('Ano, platí pro celou firmu; karta na tvoje potvrzení pořád čeká.');
    });

    expect($remembered['input'])->toMatchArray(['kind' => 'free', 'scope' => 'company'])
        ->and($remembered['result'])->toBe(ToolMemoryBlock::MARKER_INPUT_ONLY.' '.sprintf(ToolOutcome::CARD_ID, ($this->cards)()[0]['id']))
        ->and($remembered['result'])->not->toContain('zavolej nástroj znovu')
        ->and(array_column(($this->cards)(), 'status'))->toBe(['pending']);
});

/** Texty výsledků nástrojů z posledního volání modelu tahu, doslova (se větou o id karty). */
function rawResults(FakeModel $model): array
{
    $prompts = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
    $results = [];
    foreach (end($prompts)->messages as $message) {
        foreach ($message->content as $block) {
            if ($block instanceof ToolResult) {
                $results[] = [$block->content, $block->isError];
            }
        }
    }

    return $results;
}

/** Věta o čekajícím kroku bez podpisu s id karty, jak ji k výsledku připojí jádro tahu ({@see WaitingStepNote}). */
function cardIdSentence(string $id): string
{
    return ' '.WaitingStepNote::BY_WORD.' '.sprintf(ToolOutcome::CARD_ID, $id);
}

it('další zpráva: Bára kartu stáhne podle id z paměti, bez open_proposals', function () {
    ToolMemories::say($this->scene, 'Nabídky mi urguj až po pěti dnech.', Reply::withToolCall(ProposeRuleTool::NAME, CARD_MARKER_RULE));
    TimeTravel::to($this, '2026-11-23 10:04');

    ToolMemories::say($this->scene, 'Zruš to, nechci to.', function (Prompt $prompt): Reply {
        $remembered = ToolMemories::remembered($prompt, ProposeRuleTool::NAME);
        preg_match('~'.str_replace('%s', '([0-9a-f-]{36})', preg_quote(ToolOutcome::CARD_ID, '~')).'~u', $remembered['result'], $id);
        expect($id)->not->toBe([], 'Paměť nenese id karty.');

        return Reply::withToolCall(WithdrawProposalTool::NAME, ['proposal_id' => $id[1]]);
    });

    expect(array_column(($this->cards)(), 'status'))->toBe(['withdrawn']);
});

it('další zpráva: karta, která už nečeká, se podle id z paměti nestáhne, nástroj vrátí chybu', function () {
    ToolMemories::say($this->scene, 'Nabídky mi urguj až po pěti dnech.', Reply::withToolCall(ProposeRuleTool::NAME, CARD_MARKER_RULE));
    $id = ($this->cards)()[0]['id'];
    Proposals::answer($this->scene->company, $this->scene->workerId, $id, ['decision' => 'decline']);
    Turns::drainEvents();
    TimeTravel::to($this, '2026-11-23 10:04');

    $model = ToolMemories::say($this->scene, 'Zruš to.', Reply::withToolCall(WithdrawProposalTool::NAME, ['proposal_id' => $id]));

    expect(rawResults($model))->toHaveCount(1)
        ->and(rawResults($model)[0][1])->toBeTrue()
        ->and(array_column(($this->cards)(), 'status'))->not->toContain('withdrawn');
});

it('tři stejná volání propose_rule: otisk výsledku nezná id karty, třetí se odmítne jako opakování', function () {
    $model = ToolMemories::say($this->scene, 'Nabídky mi urguj až po pěti dnech.',
        Reply::withToolCall(ProposeRuleTool::NAME, CARD_MARKER_RULE, id: 'call_1'),
        Reply::withToolCall(ProposeRuleTool::NAME, CARD_MARKER_RULE, id: 'call_2'),
        Reply::withToolCall(ProposeRuleTool::NAME, CARD_MARKER_RULE, id: 'call_3'));

    expect(rawResults($model)[2])->toBe([RepeatedCallGuard::REFUSAL, true])
        ->and(($this->cards)())->toHaveCount(2);
});

it('věta s id je jen u čekající karty: chyba a výsledek bez karty ji nemají', function () {
    $foreign = Rules::refused(Companies::create('Svoboda stavby')->id);
    $model = ToolMemories::say($this->scene, 'Zapiš si to.',
        Reply::withToolCall(ProposeRuleTool::NAME, ['about_price_or_discount' => false, 'kind' => 'free', 'sentence' => 'Nabídky urguj po pěti dnech.', 'scope' => 'company', 'scope_id' => $foreign], id: 'call_error'),
        ToolMemories::listing());

    $results = rawResults($model);
    expect($results)->toHaveCount(2)
        ->and($results[0][1])->toBeTrue()
        ->and($results[0][0])->not->toContain(WaitingStepNote::BY_WORD)->not->toContain('Id pro nástroje')
        ->and($results[1][0])->not->toContain(WaitingStepNote::BY_WORD)->not->toContain('Id pro nástroje');
});

it('táž čekající karta (sloučení lidí, platba): výsledek nese její id i podruhé', function () {
    $company = $this->scene->company;
    $first = People::create($company, 'Jan Novák', '+420602111222');
    $second = People::create($company, 'Honza Novák', '+420777999888');
    $job = DocumentDrafts::job($company);
    $doc = DocumentDrafts::create($company, job: $job);
    expect(CompanyActions::run($company, new IssueDocumentContent($doc, lumpSum: 237500))->ok())->toBeTrue();
    foreach ([$first, $second, $job] as $known) {
        BlindFake::knows($known, 'příprava testu');
    }
    $payment = ['job_id' => $job, 'document_number' => null, 'amount' => 1000, 'another_instalment' => false];

    $model = ToolMemories::say($this->scene, 'Slouč je a Horák dal tisícovku.',
        Reply::withToolCall(ProposePersonMergeTool::NAME, ['from_person_id' => $first, 'into_person_id' => $second], id: 'merge_1'),
        Reply::withToolCall(ProposePersonMergeTool::NAME, ['from_person_id' => $second, 'into_person_id' => $first], id: 'merge_2'),
        Reply::withToolCall(RecordPaymentTool::NAME, $payment, id: 'pay_1'),
        Reply::withToolCall(RecordPaymentTool::NAME, $payment, id: 'pay_2'));

    $cards = CompanyContext::run($company->id, fn () => DB::table('proposals')->whereRaw("payload->'command' is not null")->orderBy('created_at')->get(['id', 'payload'])
        ->mapWithKeys(fn (object $card) => [json_decode($card->payload, true)['command']['type'] => $card->id])->all());
    $results = rawResults($model);
    expect($results)->toHaveCount(4)
        ->and($results[0][0])->toEndWith(cardIdSentence($cards['merge_persons']))
        ->and($results[1][0])->toEndWith(cardIdSentence($cards['merge_persons']))
        ->and($results[2][0])->toEndWith(cardIdSentence($cards['record_payment']))
        ->and($results[3][0])->toEndWith(cardIdSentence($cards['record_payment']));
});

it('obnovený tah: výsledek téhož volání nese id karty, kterou založilo', function () {
    $turn = new AssistantTurn((string) Str::uuid7(), $this->scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $run = new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($this->scene->company->id, $this->scene->workerId));
    $call = new ToolCall('call_rule', ProposeRuleTool::NAME, (string) json_encode(CARD_MARKER_RULE));
    $gate = fn () => app(ProposeDecision::class)->apply($call, $run, new GateVerdict(ProposeDecision::NAME));

    $first = $gate();
    $again = $gate();

    expect($first->cards->waitingId)->toBe($first->proposalId)->not->toBeNull()
        ->and(app(WaitingStepNote::class)->noted($again, $this->scene->company->id)->text)->toEndWith(cardIdSentence((string) $first->proposalId))
        ->and(($this->cards)())->toHaveCount(1);
});

it('karta zprávy zákazníkovi: paměť přehrává celý výsledek i s větou o čekajícím kroku a id karty', function () {
    WriteCustomerScene::install();
    Outbound::at('2026-11-23 10:00');
    WriteCustomerScene::asks($this->scene);
    WriteCustomerScene::introduced($this->scene, 'Jan Dvořák', '+420777000004', 'Kdy dorazíte?');
    Turns::drainEvents();
    $draft = WriteCustomerScene::write($this->scene, ['name' => 'Jan Dvořák', 'text' => 'Dobrý den, pan Hájek přijde ráno.'], 'call_draft');
    TradesmanTurns::ask($this->scene, 'Napiš Dvořákovi, že přijdu ráno.', [$draft, ReplyTurns::checkPasses(), Reply::withText('Hotovo.')]);
    Turns::drainEvents();
    $card = CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [CustomerReplyCommand::NAME])->value('id'));
    TimeTravel::to($this, '2026-11-23 10:10');
    $remembered = null;

    ToolMemories::say($this->scene, 'Co je s tou zprávou?', function (Prompt $prompt) use (&$remembered): Reply {
        $remembered = ToolMemories::remembered($prompt, WriteCustomerTool::NAME)['result'];

        return Reply::withText('Čeká na tebe.');
    });

    expect($card)->not->toBeNull()
        ->and($remembered)->toStartWith(CustomerCard::PENDING)->toEndWith(cardIdSentence((string) $card));
});
