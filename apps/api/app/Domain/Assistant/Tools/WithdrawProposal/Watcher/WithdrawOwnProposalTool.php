<?php

namespace App\Domain\Assistant\Tools\WithdrawProposal\Watcher;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\PersonaBrief;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\Outcome\ToolHandover;
use App\Domain\Assistant\Tools\TextQuestion\TextQuestion;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\WithdrawProposal\ProposalWithdrawal;
use App\Domain\Assistant\Tools\WithdrawProposal\WithdrawProposalTool;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnOrigins;
use App\Support\Tenancy\CompanyContext;

/**
 * Hlídač vezme zpátky svou kartu (#1171): `withdraw_own_proposal(proposal_id, note)`. Varianta {@see WithdrawProposalTool}
 * pro myšlení, jádro sdílí ({@see ProposalWithdrawal}). Jestli karta ještě platí, posoudí model (ADR 0041); rozsah
 * určuje kód: jen karta, kterou založilo myšlení ({@see TurnOrigins::fromThinking()}), ve firmě tahu (zakladatel
 * 18. 11. 2026: „Jen karty, které sám založil (Recommended)“). Kartu z rozhovoru ani od zákazníka nestáhne, o té dá
 * řemeslníkovi vědět oznámením ({@see NotifyTradesmanTool}). Karta jiné firmy je pro něj ID, které neexistuje.
 *
 * Stopa po stažení (zakladatel 18. 11. 2026: „Ano, krátká věta (Recommended)“): větu `note` píše model, nástroj ji jen
 * podá (`ToolOutcome::$handover->conversationNote`) a režim ji zapíše do Rozhovoru řemeslníka
 * (`TradesmanNote` v modulu režimu Hlídače) a modelu řekne, jestli tam je.
 * Výsledek nese stažený návrh, takže tah, který jen stáhl kartu, zapíše `acted` (rozhodnutí orchestrátora v #1171).
 *
 * TODO(#746): případ v eval sadě přibude s evaly Hlídače; evaly se teď nespouštějí.
 */
final readonly class WithdrawOwnProposalTool implements TurnTool
{
    public const string NAME = 'withdraw_own_proposal';

    private const string DESCRIPTION = 'Zavolej, když chceš vzít zpátky kartu, kterou jsi řemeslníkovi sama založila v přemýšlení (v waiting_for_tradesman má yours: true), a ona mezitím přestala platit: třeba ses ptala, jestli zákazníkovi připomenout nabídku, a on ji mezitím přijal. '
        .'Kartu z rozhovoru s řemeslníkem ani nic, co přišlo od zákazníka, zpátky nevezmeš; když to podle tebe už neplatí, dej mu vědět přes notify_tradesman.';

    /** Oslovení a rod jsou data vrstvy 4 ({@see PersonaBrief}), popis se na ně jen odvolává (#398). */
    private const string NOTE_DESCRIPTION = 'Krátká věta pro řemeslníka, co jsi vzala zpátky a proč, jako když mu to říkáš osobně. Zůstane mu v rozhovoru s tebou. '
        .'Oslovuješ ho a o sobě mluvíš, jak stojí v části „'.PersonaBrief::HEADING.'“.';

    private const string PROPOSAL_DESCRIPTION = 'ID karty z waiting_for_tradesman.';

    /** Co se stalo s větou, doplní režim, který ji zapisuje. */
    public const string WITHDRAWN = 'Vzala jsi to zpět, řemeslník už to neuvidí jako čekající.';

    public const string EMPTY_NOTE = 'Chybí věta pro řemeslníka, nic jsi zpátky nevzala. Napiš do note, co bereš zpátky a proč.';

    public const string NOT_YOURS = 'Tuhle kartu jsi nezaložila v přemýšlení ty, zpátky ji nevezmeš. Když podle tebe už neplatí, dej mu vědět přes notify_tradesman.';

    public function __construct(private ProposalWithdrawal $withdrawal, private TurnOrigins $origins) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'proposal_id' => ['type' => 'string', 'description' => self::PROPOSAL_DESCRIPTION],
                'note' => ['type' => 'string', 'minLength' => 1, 'maxLength' => TextQuestion::MAX_QUESTION_LENGTH, 'description' => self::NOTE_DESCRIPTION],
            ],
            'required' => ['proposal_id', 'note'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Třída rizika je typ akce (ADR 0041): stažení vlastní karty nic neposílá a potvrzení nepotřebuje. */
    public function riskType(): string
    {
        return WithdrawProposal::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    /** Jen Hlídač: v rozhovoru s řemeslníkem bere Bára zpátky přes {@see WithdrawProposalTool}. */
    public function modes(): array
    {
        return [AssistantMode::Watcher];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $note = $call->input['note'] ?? null;
        if (! is_string($note) || trim($note) === '') {
            return ToolOutcome::error(self::EMPTY_NOTE);
        }
        $card = $this->withdrawal->find($run, $call->input['proposal_id'] ?? null);
        if ($card === null) {
            return ToolOutcome::error(ProposalWithdrawal::NOT_FOUND);
        }
        if (! $this->fromThinking($run, $card)) {
            return ToolOutcome::error(self::NOT_YOURS);
        }

        $result = $this->withdrawal->withdraw($run, $card);

        return $result->ok()
            ? new ToolOutcome(self::WITHDRAWN, actionInvocationId: $result->invocationId, proposalId: $card->id, handover: new ToolHandover(conversationNote: trim($note)))
            : ToolOutcome::fromAction($result, $this->withdrawal->refused($result));
    }

    /** Vznikla karta v myšlení? Karta bez tahu ne. */
    private function fromThinking(ToolRun $run, Proposal $card): bool
    {
        return $card->turn_id !== null && CompanyContext::run($run->turn->companyId, fn (): bool => $this->origins->fromThinking($card->turn_id));
    }
}
