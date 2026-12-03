<?php

namespace App\Domain\Assistant\Modes\Tradesman\Totals;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Calls\ModelCalls;
use App\Domain\Ai\Calls\RecordedCall;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordTotal;
use App\Support\Tenancy\CompanyContext;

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
    public function __construct(
        private TurnJournal $journal,
        private RecordKinds $kinds,
    ) {}

    /** Sečetl tah peníze? Pak odpověď nejde řemeslníkovi bez kontroly a přemýšlení vůbec. */
    public function summed(AssistantTurn $turn): bool
    {
        return $this->journal->steps($turn)->succeeded(GetTotalTool::NAME);
    }

    /**
     * Podklady kontroly odpovědi tahu, který sečetl peníze ({@see summed()}): jen text odpovědi, dnešek a součty
     * tahu. Přemýšlení takový tah řemeslníkovi nedoručí.
     *
     * @return array{text: string, today: string, totals: list<array<string, mixed>>}
     */
    public function basis(AssistantTurn $turn, Actor $actor, string $text): array
    {
        return [
            'text' => $text,
            'today' => CompanyContext::run($turn->companyId, fn (): string => TurnClock::now()->format('Y-m-d')),
            'totals' => array_map(fn (RecordTotal $total): array => $total->cited(), $this->totals($turn, $actor)),
        ];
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
