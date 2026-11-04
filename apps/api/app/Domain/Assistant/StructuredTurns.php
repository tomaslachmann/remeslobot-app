<?php

namespace App\Domain\Assistant;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\StopReason;
use App\Domain\Assistant\Context\AgentVersion;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnState;
use App\Domain\Assistant\Modes\TurnModes;
use App\Support\Tenancy\CompanyContext;
use LogicException;
use RuntimeException;
use UnexpectedValueException;

/**
 * Tah bez nástrojů, ve kterém model odpoví JSON objektem podle schématu, synchronně v požadavku
 * (živá krystalizace diktátu, návrh §3.1: POST okna vrací stav slotů hned, žádná fronta).
 * Volající tah založí, položí jednu nebo víc otázek ({@see ask()}) a ukončí ho; mezi tím zapisuje,
 * co tah zahodil ({@see discard()}). Kroky a útratu vede tentýž deník jako smyčka tahu, takže
 * tah jde přehrát a změřit stejně. Podle režimu se nevětví: nastavení modelu a instrukce
 * (vrstva 3) dává modul režimu.
 *
 * Zámek subjektu drží volající: na subjektu běží nejvýš jeden tah a tah, který po pádu požadavku
 * zůstal běžet, {@see start()} ukončí ({@see abandon()}).
 */
final readonly class StructuredTurns
{
    /** Chyba tahu, který ukončil až další tah téhož subjektu (požadavek spadl uprostřed). */
    public const string ABANDONED = 'abandoned';

    public function __construct(
        private Model $model,
        private TurnJournal $journal,
        private TurnModes $modes,
    ) {}

    /**
     * Založí běžící tah subjektu se vstupy po `$afterInputId` (výlučně) až po `$lastInputId`.
     * `$trigger` je podnět tahu (`assistant_turns.trigger`), `$versioned` co kromě instrukcí
     * režimu jde modelu stejně pro všechny firmy ({@see AgentVersion()}).
     *
     * @param  list<mixed>  $versioned
     */
    public function start(string $companyId, AssistantMode $mode, string $subjectType, string $subjectId, ?string $afterInputId, string $lastInputId, string $trigger, array $versioned): AssistantTurn
    {
        $this->abandon($companyId, $subjectType, $subjectId);

        return $this->journal->start($companyId, $mode, $subjectType, $subjectId, $afterInputId, $lastInputId, $this->agentVersion($mode, $versioned), $trigger)
            ?? throw new RuntimeException("Na subjektu {$subjectType} {$subjectId} mezitím začal jiný tah; zámek subjektu drží volající.");
    }

    /**
     * Ukončí tah subjektu, který po pádu požadavku zůstal běžet, jako `failed` s chybou
     * {@see ABANDONED}; synchronní tah po pádu nikdo nedokončí.
     */
    public function abandon(string $companyId, string $subjectType, string $subjectId): void
    {
        $abandoned = $this->journal->running($companyId, $subjectType, $subjectId);

        if ($abandoned !== null) {
            $this->journal->finish($abandoned, TurnState::Failed, self::ABANDONED);
        }
    }

    /**
     * Verze agenta tahu podle výstupního schématu: instrukce režimu (vrstva 3) a `$versioned`,
     * tedy výstupní schémata a šablona otázky, které volající modelu posílá. Konstituce ani věta
     * o počtu nástrojů tah bez nástrojů nedostane, proto v otisku nejsou.
     *
     * @param  list<mixed>  $versioned
     */
    public function agentVersion(AssistantMode $mode, array $versioned): string
    {
        return AgentVersion::of([$this->modes->of($mode)->instructions(), ...$versioned]);
    }

    /**
     * Otázka tahu: instrukce režimu (vrstva 3) a `$company` (vrstva 4, data firmy) jako stabilní
     * prefix, `$system` jako proměnná část systému a `$message` jako první zpráva. Přemýšlení dává
     * režim, úsilí taky, pokud ho volající nezvýší (finální průchod diktátu).
     */
    public function prompt(AssistantMode $mode, string $company, string $system, string $message, OutputSchema $schema, ?Effort $effort = null): Prompt
    {
        $module = $this->modes->of($mode);

        return new Prompt(
            system: $system,
            messages: [Message::user($message)],
            purpose: Prompt::PURPOSE_TURN,
            outputSchema: $schema,
            effort: $effort ?? $module->effort(),
            thinking: $module->thinking(),
            parallelToolCalls: false,
            stablePrefix: [PrefixSegment::short($module->instructions()), PrefixSegment::long($company)],
        );
    }

    /**
     * Zavolá model za firmu tahu, odpověď uloží jako krok (i selhané volání) a vrátí její JSON
     * objekt, který port ověřil proti schématu promptu.
     *
     * @return array<string, mixed>
     *
     * @throws ModelFailed když model selže
     * @throws TurnAbandoned když tah mezitím převzal jiný požadavek (zámek subjektu vypršel)
     * @throws UnexpectedValueException když model neskončil odpovědí podle schématu (useknutá, odmítnutá)
     */
    public function ask(AssistantTurn $turn, Prompt $prompt): array
    {
        try {
            $reply = CompanyContext::actingFor($turn->companyId, fn () => $this->model->reply($prompt));
        } catch (ModelFailed $failure) {
            if ($failure->callId !== null && $this->owns($turn)) {
                $this->journal->recordFailure($turn, $failure->callId);
            }

            throw $failure;
        }
        if (! $this->owns($turn)) {
            throw new TurnAbandoned($turn->id);
        }
        $this->journal->recordReply($turn, $reply->callId ?? throw new LogicException('Odpověď tahu nemá záznam volání.'));

        if ($reply->stopReason !== StopReason::EndTurn) {
            throw new UnexpectedValueException("Model neodpověděl podle schématu (stop_reason {$reply->stopReason->value}).");
        }

        return $reply->outputObject();
    }

    /** Běží tah pořád jako ten jediný na svém subjektu (nepřevzal ho jiný požadavek)? */
    private function owns(AssistantTurn $turn): bool
    {
        return $this->journal->running($turn->companyId, $turn->subjectType, $turn->subjectId)?->id === $turn->id;
    }

    /** Položka, kterou tah zahodil (klíč slotu a důvod), jako krok tahu pro eval. */
    public function discard(AssistantTurn $turn, string $slot, string $reason): void
    {
        $this->journal->recordDiscard($turn, $slot, $reason);
    }

    /** Ukončí tah: bez chyby `done`, s chybou `failed`. */
    public function finish(AssistantTurn $turn, ?string $error = null): void
    {
        $this->journal->finish($turn, $error === null ? TurnState::Done : TurnState::Failed, $error);
    }
}
