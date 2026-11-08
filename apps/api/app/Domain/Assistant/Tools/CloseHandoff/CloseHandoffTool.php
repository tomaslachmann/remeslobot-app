<?php

namespace App\Domain\Assistant\Tools\CloseHandoff;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Actions\AnswerInConversation;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Str;

/**
 * Předání, které Bára zavře sama podle odpovědi řemeslníka v rozhovoru (#616, zakladatel 7. 11. 2026:
 * „Bára ji zavře sama (Recommended)“; 8. 11. 2026: „Jen předání (Recommended)“): `close_handoff(proposal_id, said)`.
 * Že je to odpověď, posoudí model (ADR 0041). Kód hlídá jen to, co je jeho: že věc patří firmě a čeká,
 * že ji jde v rozhovoru zavřít ({@see AnswerInConversation}) a že `said` jsou doslova řemeslníkova slova
 * z tohoto tahu, takže se do odpovědi nedostane to, co řekl někdo jiný (třeba zákazník v obsahu).
 *
 * Sám nástroj zákazníkovi nic neposílá: po zavření na to naváže samostatný tah ({@see CustomerFollowUp}, #731;
 * zakladatel 8. 11. 2026: „Bára mu odpoví (Recommended)“), když k zákazníkovi vůbec jde. Výsledek Báře řekne
 * po pravdě, co bude dál, ať to neřekne řemeslníkovi jinak.
 * Jen režim řemeslníka: řemeslník a zákazník nesdílejí nástroje (`ToolModeSidesTest`).
 */
final readonly class CloseHandoffTool implements TurnTool
{
    public const string NAME = 'close_handoff';

    private const string DESCRIPTION = 'Zavolej, když ti řemeslník tady v rozhovoru odpověděl na věc od zákazníka, která na něj čekala (mezi open_proposals s kind handoff, je u ní, co zákazník chtěl). '
        .'Věc se tím u něj vyřídí a výsledek ti řekne, jestli se to zákazník dozví. '
        .'Posuď, jestli je to opravdu odpověď na tuhle věc: když se jen ptá, přemýšlí nahlas nebo mluví o něčem jiném, nevolej to. '
        .'Jiné věci než handoff si vyřizuje sám ťuknutím, ty takhle zavřít nejde.';

    private const string PROPOSAL_DESCRIPTION = 'ID té věci z open_proposals.';

    private const string SAID_DESCRIPTION = 'Jeho slova k téhle věci, doslova z jeho zprávy, jak je napsal, nic nepřidávej. Když ve zprávě řeší víc věcí, vezmi jen to, co se týká téhle.';

    public const string SETTLED = 'Vyřízeno, tahle věc na řemeslníka už nečeká.';

    /** Zákazník se to dozví v samostatném tahu; cena, termín, dostupnost a sleva jdou přes kartu (#731). */
    public const string CLOSED = self::SETTLED.' Zákazníkovi to hned napíšeš podle slov řemeslníka, samostatně. Řekni řemeslníkovi po pravdě, že to zákazníkovi předáš, a když v tom je cena, termín, dostupnost nebo sleva, že řemeslníkovi přijde karta ke schválení.';

    public const string NOT_WAITING = 'Tahle věc už na něj nečeká, znovu ji neřeš.';

    public const string NOT_CLOSABLE = 'Tohle se takhle nevyřizuje, o tom rozhodne on sám ťuknutím.';

    /** Nejkratší slova, která jde brát jako odpověď: jeden znak se v jeho zprávě najde skoro vždycky. */
    private const int MIN_SAID_LENGTH = 2;

    public const string NOT_HIS_WORDS = 'Tohle v jeho zprávě doslova není. Pošli přesně jeho slova k téhle věci; když k tomu nic neřekl, nevolej to.';

    public function __construct(
        private Actions $actions,
        private Proposals $proposals,
        private TurnSubjects $subjects,
        private TurnModes $modes,
        private CustomerFollowUp $followUps,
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
                'said' => ['type' => 'string', 'minLength' => self::MIN_SAID_LENGTH, 'description' => self::SAID_DESCRIPTION],
            ],
            'required' => ['proposal_id', 'said'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Třída rizika je typ akce (ADR 0041): řemeslník to řekl sám, potvrzení nepotřebuje. */
    public function riskType(): string
    {
        return AnswerInConversation::class;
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
        $id = $call->input['proposal_id'] ?? null;
        $said = $call->input['said'] ?? null;

        // Obnova tahu kontroly stavu přeskočí: akce pod tímto klíčem už proběhla.
        $done = $this->actions->completed($run->actor(), AnswerInConversation::class, $run->idempotencyKey);
        if ($done !== null && is_string($id)) {
            return ToolOutcome::fromAction($done, $this->closed($run, strtolower($id)));
        }

        if (! is_string($id) || ! is_string($said) || ! $this->waiting($run, strtolower($id))) {
            return ToolOutcome::error(self::NOT_WAITING);
        }
        if (! $this->isHisWords($run, trim($said))) {
            return ToolOutcome::error(self::NOT_HIS_WORDS);
        }

        return $this->outcome($run, strtolower($id), $this->actions->run($run->actor(), new AnswerInConversation(strtolower($id), trim($said)), $run->idempotencyKey));
    }

    private function outcome(ToolRun $run, string $id, Result $result): ToolOutcome
    {
        if ($result->ok()) {
            return ToolOutcome::fromAction($result, $this->closed($run, $id));
        }

        return ToolOutcome::fromAction($result, $result->rejectionCode('') === 'not_closable_in_conversation' ? self::NOT_CLOSABLE : self::NOT_WAITING);
    }

    /** Co po zavření Bára řemeslníkovi po pravdě řekne: předá to zákazníkovi, nebo proč ne. */
    private function closed(ToolRun $run, string $id): string
    {
        $obstacle = CompanyContext::run($run->turn->companyId, fn (): ?string => $this->followUps->obstacle(Proposal::query()->findOrFail($id), AssistantMode::Customer));

        return $obstacle === null ? self::CLOSED : self::SETTLED.' '.$obstacle;
    }

    /** Čeká ta věc na uživatele tahu, vidí ji ve své firmě a nepatří do cizího rozhovoru? */
    private function waiting(ToolRun $run, string $id): bool
    {
        $owner = $run->actor()->id ?? '';

        return Str::isUuid($id) && CompanyContext::run($run->turn->companyId, fn (): bool => UserContext::run($owner, fn (): bool => $this->proposals->open()->whereKey($id)->exists()));
    }

    /** Je `$said` doslova v některé řemeslníkově zprávě z tohoto tahu? */
    private function isHisWords(ToolRun $run, string $said): bool
    {
        if (mb_strlen($said) < self::MIN_SAID_LENGTH) {
            return false;
        }
        $turn = $run->turn;
        $inputs = CompanyContext::run($turn->companyId, fn () => $this->subjects->get($turn->subjectType)
            ->inputs($turn->subjectId, $this->modes->of($turn->mode)->sources(), $turn->afterInputId, $turn->lastInputId, resume: true));

        foreach ($inputs->items as $input) {
            if (str_contains($input->body, $said)) {
                return true;
            }
        }

        return false;
    }
}
