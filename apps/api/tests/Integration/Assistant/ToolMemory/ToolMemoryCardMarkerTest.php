<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\WithdrawProposal\WithdrawProposalTool;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;

/*
 * Značka paměti podle důvodu a id čekající karty ve výsledku (#1714, audit jádra B5). Karta ke schválení se v paměti
 * přehrává jen vstupem (#1685): značka u ní neradí „zavolej nástroj znovu“ (to by u zápisu zopakovalo kartu), ale říká,
 * že stav se mohl změnit a zjišťuje se čtením. Výsledek, který se nevešel, má značku jako dřív (`ToolMemoryBlockTest`).
 * Odvozený fake: odpověď čte id a značku z promptu. „Teď“ je pondělí 23. 11. 2026 10:00, druhá zpráva přijde v 10:04.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | `propose_rule` založí kartu | výsledek nese její id; `withdraw_proposal` s tím id ji v témže tahu stáhne |
 * | další zpráva, v paměti je volání, které kartu založilo | řádek se vstupem a značkou „nepřehrává se, stav zjisti čtením, zápis neopakuj“, ne „zavolej znovu“; Bára kartu nezakládá znovu |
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
        ->and($remembered['result'])->toBe(ToolMemoryBlock::MARKER_INPUT_ONLY)
        ->and($remembered['result'])->not->toContain('zavolej nástroj znovu')
        ->and(array_column(($this->cards)(), 'status'))->toBe(['pending']);
});
