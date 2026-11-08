<?php

namespace App\Domain\Assistant\Tools\WithdrawProposal;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\TurnOrigins;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * Bára vezme zpátky svou kartu (#762, návrh rešerše z #216, zakladatel o něm výslovně nerozhodl):
 * `withdraw_proposal(proposal_id)`. Jestli ji má vzít zpátky, posoudí model (ADR 0041). Kód hlídá jen to,
 * co je jeho: že je karta z tahu tohoto rozhovoru s tímto řemeslníkem ({@see TurnOrigins::conversationOwner()})
 * a že ji ten řemeslník vůbec smí vidět. Kartu z cizího soukromého rozhovoru nebo z jiné firmy Bára
 * nerozezná od ID, které neexistuje; nic o ní neprozradí.
 *
 * Bez `reason`: důvod stažení se nikam neukládá. Příkaz nic neposílá ani nepřevádí a o stažení Báry
 * nikdo nerozhodoval, takže navazující tah nevznikne (`WithdrawnBy`, #761).
 * Obnovu tahu řeší klíč v `Actions::run`: původ a viditelnost karty stažení nemění.
 * Jen režim řemeslníka: řemeslník a zákazník nesdílejí nástroje (`ToolModeSidesTest`).
 */
final readonly class WithdrawProposalTool implements TurnTool
{
    public const string NAME = 'withdraw_proposal';

    private const string DESCRIPTION = 'Zavolej, když chceš vzít zpátky něco, co jsi řemeslníkovi tady v rozhovoru sama navrhla nebo na co ses ho zeptala, a ještě to na něj čeká (mezi open_proposals): řekl ti, že to chce jinak, nebo se mezitím změnilo to, z čeho jsi vycházela. '
        .'Hned potom mu řekni, co děláš místo toho. '
        .'Když se jen ptá, přemýšlí nahlas nebo to chce nechat na později, nevolej to. '
        .'Co přišlo od zákazníka (kind handoff) nebo vzniklo v rozhovoru s někým jiným, zpátky nevezmeš, to nech na něm.';

    private const string PROPOSAL_DESCRIPTION = 'ID té věci z open_proposals.';

    public const string WITHDRAWN = 'Vzala jsi to zpět, řemeslník už to neuvidí jako čekající.';

    public const string ALREADY_DECIDED = 'Tohle už na něj nečeká, o tom rozhodl.';

    public const string ALREADY_WITHDRAWN = 'Tohle už na něj nečeká, už je to vzaté zpátky.';

    public const string NOT_YOURS = 'Tohle jsi nenavrhovala ty, to nech na něm.';

    /** Karta s nabídkou zrušení: rozhoduje o ní řemeslník, ne Bára ({@see WithdrawProposal}). */
    public const string HIS_CALL_NOW = 'Tohle už sama zpátky nevezmeš, teď o tom rozhoduje on.';

    /** Totéž pro ID, které neexistuje, i pro kartu, kterou tenhle řemeslník vidět nesmí. */
    public const string NOT_FOUND = 'Tohle tu nevidím, takže jsi nic zpátky nevzala.';

    public function __construct(
        private Actions $actions,
        private ProposalSubjects $subjects,
        private TurnOrigins $origins,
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
        if (! $this->fromThisConversation($run, $card)) {
            return ToolOutcome::error(self::NOT_YOURS);
        }

        $result = $this->actions->run($run->actor(), new WithdrawProposal($card->id), $run->idempotencyKey);

        return ToolOutcome::fromAction($result, $result->ok() ? self::WITHDRAWN : $this->refused($result));
    }

    /** Karta, kterou řemeslník tahu ve své firmě vidí; rozhodnutá taky, ať se Bára dozví, jak to dopadlo. */
    private function visibleCard(ToolRun $run, mixed $id): ?Proposal
    {
        if (! is_string($id) || ! Str::isUuid($id)) {
            return null;
        }
        $card = CompanyContext::run($run->turn->companyId, fn (): ?Proposal => Proposal::query()->whereKey(strtolower($id))->first());

        return $card !== null && $this->subjects->visibleTo($card->subject_type, $card->subject_id, $run->actor()->id) ? $card : null;
    }

    /** Vznikla karta v tahu rozhovoru s řemeslníkem, za kterého Bára teď jedná? */
    private function fromThisConversation(ToolRun $run, Proposal $card): bool
    {
        $owner = $card->turn_id === null ? null : CompanyContext::run($run->turn->companyId, fn (): ?string => $this->origins->conversationOwner($card->turn_id));

        return $owner !== null && $owner === $run->actor()->id;
    }

    /** Proč to nešlo, po pravdě: rozhodl, už je to stažené, nebo to teď drží on. */
    private function refused(Result $result): string
    {
        if ($result->rejectionCode('') !== 'already_decided') {
            return self::HIS_CALL_NOW;
        }

        return ($result->data['status'] ?? null) === ProposalStatus::Withdrawn->value ? self::ALREADY_WITHDRAWN : self::ALREADY_DECIDED;
    }
}
