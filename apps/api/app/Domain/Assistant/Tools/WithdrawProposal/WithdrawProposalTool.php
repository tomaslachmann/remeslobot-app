<?php

namespace App\Domain\Assistant\Tools\WithdrawProposal;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Support\Tenancy\CompanyContext;

/**
 * Bára vezme zpátky svou kartu (#762, návrh rešerše z #216, zakladatel o něm výslovně nerozhodl):
 * `withdraw_proposal(proposal_id)`. Jestli ji má vzít zpátky, posoudí model (ADR 0041). Kód hlídá jen to,
 * co je jeho: že je karta z tahu tohoto rozhovoru s tímto řemeslníkem ({@see CardConversation::raisedInConversationOf()}, tatáž definice
 * jako fakt `yours` v `open_proposals`)
 * a že ji ten řemeslník vůbec smí vidět. Kartu z cizího soukromého rozhovoru nebo z jiné firmy Bára
 * nerozezná od ID, které neexistuje; nic o ní neprozradí.
 *
 * Bez `reason`: důvod stažení se nikam neukládá. Příkaz nic neposílá ani nepřevádí a o stažení Báry
 * nikdo nerozhodoval, takže navazující tah nevznikne (`WithdrawnBy`, #761).
 * Obnovu tahu řeší klíč příkazu: původ a viditelnost karty stažení nemění.
 * Jen režim řemeslníka: řemeslník a zákazník nesdílejí nástroje (`ToolModeSidesTest`). Hlídač má vlastní variantu se
 * svým pravidlem původu ({@see Watcher\WithdrawOwnProposalTool}, #1171); jádro sdílí ({@see ProposalWithdrawal}).
 */
final readonly class WithdrawProposalTool implements TurnTool
{
    public const string NAME = 'withdraw_proposal';

    private const string DESCRIPTION = 'Zavolej, když chceš vzít zpátky něco, co jsi řemeslníkovi tady v rozhovoru sama navrhla nebo na co ses ho zeptala, a ještě to na něj čeká (mezi open_proposals): řekl ti, že to chce jinak, nebo se mezitím změnilo to, z čeho jsi vycházela. '
        .'Hned potom mu řekni, co děláš místo toho. '
        .'Když se jen ptá, přemýšlí nahlas nebo to chce nechat na později, nevolej to. '
        .'Co přišlo od zákazníka (kind handoff) nebo vzniklo v rozhovoru s někým jiným, zpátky nevezmeš, to nech na něm.';

    private const string PROPOSAL_DESCRIPTION = 'ID té věci z open_proposals.';

    /** Fakt o věci, ne o stažení, ani zákazem (rozhodnutí zakladatele 9. 12. 2026, živá zkouška 21 k #2153, k6 k #2311: „Předchozí verzi jsem stáhla“). TODO(#746): bez evalu. */
    public const string WITHDRAWN = 'Tohle už neplatí a nic se z toho neprovede. Řemeslníka zajímá jen, co platí teď: řekni mu, co jsi připravila místo toho, a když nic, tak že to neuděláš.';

    public const string ALREADY_DECIDED = ProposalWithdrawal::ALREADY_DECIDED;

    public const string ALREADY_WITHDRAWN = ProposalWithdrawal::ALREADY_WITHDRAWN;

    /**
     * Věc, kterou Bára v tomhle rozhovoru nenavrhla (`yours: false`): co dál, ať stará verze nečeká vedle nové (review #2153
     * S1). TODO(#746): bez evalu.
     */
    public const string NOT_YOURS = 'Tohle jsi nenavrhovala ty (v open_proposals to má yours: false), zpátky to vzít nejde. Když to řemeslník chce jinak, zapiš jeho ne jeho slovy přes answer_card a pak připrav novou verzi, ať vedle nové nečeká i stará; jinak to nech na něm.';

    /** Karta s nabídkou zrušení: rozhoduje o ní řemeslník, ne Bára ({@see WithdrawProposal}). */
    public const string HIS_CALL_NOW = ProposalWithdrawal::HIS_CALL_NOW;

    /** Totéž pro ID, které neexistuje, i pro kartu, kterou tenhle řemeslník vidět nesmí. */
    public const string NOT_FOUND = ProposalWithdrawal::NOT_FOUND;

    public function __construct(
        private ProposalWithdrawal $withdrawal,
        private ProposalSubjects $subjects,
        private CardConversation $cards,
    ) {}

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
            ],
            'required' => ['proposal_id'],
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

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $card = $this->visibleCard($run, $call->input['proposal_id'] ?? null);
        if ($card === null) {
            return ToolOutcome::error(self::NOT_FOUND);
        }
        if (! CompanyContext::run($run->turn->companyId, fn (): bool => $this->cards->raisedInConversationOf($card, $run->actor()->id))) {
            return ToolOutcome::error(self::NOT_YOURS)->about($card->id);
        }

        $result = $this->withdrawal->withdraw($run, $card);

        return ToolOutcome::fromAction($result, $result->ok() ? self::WITHDRAWN : $this->withdrawal->refused($result))->about($card->id);
    }

    /** Karta, kterou řemeslník tahu ve své firmě vidí; rozhodnutá taky, ať se Bára dozví, jak to dopadlo. */
    private function visibleCard(ToolRun $run, mixed $id): ?Proposal
    {
        $card = $this->withdrawal->find($run, $id);

        return $card !== null && $this->subjects->visibleTo($card->subject_type, $card->subject_id, $run->actor()->id) ? $card : null;
    }
}
