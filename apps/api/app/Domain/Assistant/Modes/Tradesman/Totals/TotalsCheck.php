<?php

namespace App\Domain\Assistant\Modes\Tradesman\Totals;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Calls\ModelCalls;
use App\Domain\Ai\Calls\RecordedCall;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Conversation\Kinds\EntryThinking;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordTotal;
use App\Support\Tenancy\CompanyContext;
use UnexpectedValueException;

/**
 * Částky v odpovědi řemeslníkovi v rozhovoru (#923): tah, který sečetl peníze ({@see GetTotalTool}),
 * předá text až po kontrole ({@see ConversationAnswerCheck}). Kontrola běží jen v takovém tahu
 * (rozhodnutí manažera v #846); rozhoduje, co se v tahu stalo, ne číslice v textu (ADR 0041).
 *
 * Součty, o které se odpověď smí opřít, spočítá kód znovu z volání `get_total` v odpovědích modelu
 * tahu, ne z textu výsledku, který dostala Bára. Volání, které registr odmítne (člen bez role
 * vlastníka), žádný součet nedá. Záznam volání, který nejde přečíst, součet nedá taky: kontrola pak
 * částku spíš zastaví, než pustí.
 */
final readonly class TotalsCheck
{
    /** Kolik nálezů tah unese: nález a jeden další pokus, pak věta bez částky. */
    public const int MAX_FINDINGS = 2;

    private const string REBUKE = 'Než odpověď odešla, kontrola v ní našla částku bez opory v součtech z get_total: %s. Řemeslník zatím nic nedostal. Napiš mu odpověď znovu: částku řekni jen tak, jak je v phrase součtu, který sedí na jeho otázku, nebo ji vynech.';

    public function __construct(
        private TurnJournal $journal,
        private RecordKinds $kinds,
        private AssistantPersonas $personas,
    ) {}

    /** Sečetl tah peníze? Pak text ani přemýšlení nejdou řemeslníkovi bez kontroly. */
    public function summed(AssistantTurn $turn): bool
    {
        return $this->journal->steps($turn)->succeeded(GetTotalTool::NAME);
    }

    /**
     * Co v odpovědi nemá oporu v součtech tahu; tah, který peníze nesečetl, kontrolu neplatí.
     *
     * @return list<string>
     *
     * @throws ModelFailed|UnexpectedValueException když kontrola selže (obslouží opakování jobu)
     */
    public function findings(AssistantTurn $turn, Actor $actor, string $text, ?EntryThinking $thinking): array
    {
        if (! $this->summed($turn)) {
            return [];
        }

        // Až tady, ne v konstruktoru: režim žije v singletonu a port modelu čte konfiguraci při každém získání.
        return app(ClaimCheck::class)->findings($turn->companyId, ConversationAnswerCheck::NAME, [
            'text' => $text,
            'thinking' => $thinking?->text,
            'today' => CompanyContext::run($turn->companyId, fn (): string => TurnClock::now()->format('Y-m-d')),
            'totals' => array_map(fn (RecordTotal $total): array => $total->cited(), $this->totals($turn, $actor)),
        ]);
    }

    /**
     * Výtka k dalšímu pokusu ({@see TurnFinish::retry()}): co neprošlo a jak odpověď napsat.
     *
     * @param  list<string>  $findings
     */
    public function rebuke(array $findings): string
    {
        return sprintf(self::REBUKE, implode('; ', $findings));
    }

    /** Věta bez částky, složená kódem, když ani další pokus kontrolou neprošel. */
    public function withoutAmount(AssistantTurn $turn): string
    {
        $persona = CompanyContext::run($turn->companyId, fn () => $this->personas->of($turn->companyId));

        return $persona->tradesmanAddress->pick('Tu částku ti teď s jistotou neřeknu, zkus se zeptat jinak.', 'Tu částku vám teď s jistotou neřeknu, zkuste se zeptat jinak.');
    }

    /**
     * @return list<RecordTotal>
     */
    private function totals(AssistantTurn $turn, Actor $actor): array
    {
        $ids = $this->journal->steps($turn)->replyCallIds();
        $calls = CompanyContext::run($turn->companyId, fn (): array => ModelCalls::readable(...$ids));
        $queries = array_filter(array_merge(...array_map(fn (RecordedCall $call): array => $call->reply?->toolCalls() ?? [], $calls)), fn (ToolCall $call) => $call->name === GetTotalTool::NAME);

        return CompanyContext::run($turn->companyId, fn (): array => array_values(array_filter(array_map(function (ToolCall $call) use ($actor): ?RecordTotal {
            try {
                return GetTotalTool::total($this->kinds, $call, $actor);
            } catch (Rejection) {
                return null;
            }
        }, $queries))));
    }
}
