<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\WaitingReply;

use App\Domain\Ai\Canonical\UnsupportedFormatVersion;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\SupersedingApproval;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\AttemptFailure;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

/**
 * Platí čekající odpověď dál? (#1990, živá zkouška #2041 N2): když u řemeslníka čeká Bářina odpověď zákazníkovi
 * (`waiting_reply`, táž karta jako {@see SupersedingApproval::waiting()}) a nová odpověď odejde rovnou, rozhodne model
 * v poli `waiting_reply_stands`, jestli čekající dál čeká na schválení (`true`), nebo ji nová situace ruší a stáhne se
 * (`false`). Je to porozumění, kód jen hlídá, že model odpověděl: bez čekající odpovědi pole nic neznamená, s ní je
 * chybějící hodnota formální neúspěch a nic neodejde. Výchozí stav není. Odpověď na kartu čekající nahradí vždy
 * ({@see SupersedingApproval}), pole se tam nečte.
 */
final readonly class WaitingReplyStands
{
    public const string FIELD = 'waiting_reply_stands';

    /** TODO(#746): text pro model bez evalu. */
    public const string MISSING = 'Místnost má waiting_reply: ve waiting_reply_stands řekni, jestli čekající odpověď pořád platí (true), nebo ji tahle odpověď ruší (false). Nic neodešlo.';

    private const string DESCRIPTION = 'Jen když místnost má waiting_reply, jinak null. true: čekající odpověď pořád platí a počká na schválení řemeslníka. false: tahle odpověď ji ruší a stáhne se.';

    /** @return array<string, mixed> schéma pole, u striktního nástroje s `null` */
    public static function schema(): array
    {
        return ['type' => ['boolean', 'null'], 'description' => self::DESCRIPTION];
    }

    /** Proč odpověď z volání `$call`, která odejde rovnou, neprojde (čekající odpověď bez rozhodnutí modelu), nebo `null`. */
    public function refusal(ToolCall $call, AssistantTurn $turn): ?ToolOutcome
    {
        return self::of($call) === null && $this->waiting($turn) !== null ? ToolOutcome::error(self::MISSING)->failedAs(AttemptFailure::Formal) : null;
    }

    /**
     * Čekající odpověď, kterou podle modelu ruší odpověď z volání pod klíčem `$callKey`, která právě odešla rovnou; `null`,
     * když platí nebo žádná nečeká. Volání se obnoví ze záznamu tahu jako u odpovědi zastavené „mluvím jen já“
     * ({@see TurnRestore::callUnder()}, #1175), jen když nějaká odpověď čeká; když záznam nejde obnovit, karta čeká dál.
     */
    public function staleAfter(AssistantTurn $turn, string $callKey): ?string
    {
        $waiting = $this->waiting($turn);
        if ($waiting === null) {
            return null;
        }
        try {
            $call = app(TurnRestore::class)->callUnder($turn, $callKey, ReplyCustomerTool::NAME);
        } catch (InvalidArgumentException|ModelNotFoundException|UnsupportedFormatVersion) {
            return null;
        }

        return $call !== null && self::of($call) === false ? $waiting : null;
    }

    private static function of(ToolCall $call): ?bool
    {
        $stands = $call->input[self::FIELD] ?? null;

        return is_bool($stands) ? $stands : null;
    }

    private function waiting(AssistantTurn $turn): ?string
    {
        return CompanyContext::run($turn->companyId, fn (): ?string => app(SupersedingApproval::class)
            ->waiting(app(TurnSubjects::class)->proposalSubjectOf($turn), CustomerReplyCommand::NAME)?->id);
    }
}
