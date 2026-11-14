<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Ai\Calls\ModelCalls;
use App\Domain\Ai\Canonical\UnsupportedFormatVersion;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\TurnTools;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

/**
 * Rozpracovaný tah ze záznamu volání modelu ({@see TurnLoop}): rozhovor a odpověď posledního kroku
 * `model_reply`, ze kterých tah pokračuje, a co z té odpovědi zůstalo neprovedené, když tah končí zálohou.
 */
final readonly class TurnRestore
{
    public function __construct(private TurnJournal $journal, private TurnTools $tools) {}

    /**
     * Rozhovor a odpověď uloženého kroku, se kterými tah pokračuje.
     *
     * @return array{Prompt, Reply}
     *
     * @throws InvalidArgumentException|ModelNotFoundException|UnsupportedFormatVersion když záznam chybí, kodek ho nepřečte
     *                                                                                  nebo katalog jeho nástroje už nemá
     */
    public function resumed(AssistantTurn $turn, string $modelCallId): array
    {
        [$prompt, $reply] = $this->restore($turn, $modelCallId);
        $this->requireCatalogued($prompt);

        return [$prompt, $reply];
    }

    /**
     * Co se mělo stát: volání nástrojů poslední odpovědi modelu (i vynucené, {@see TurnAnswer::calls()})
     * bez výsledku, i ta, o kterých brána ještě nerozhodla. Když odpověď nejde obnovit, aspoň volání
     * s rozhodnutím brány.
     *
     * @return list<array{reply_seq: int, tool_index: int, tool_name: string}>
     */
    public function pendingTools(AssistantTurn $turn): array
    {
        $steps = $this->journal->steps($turn);
        $last = $steps->lastReply();

        if ($last === null) {
            return [];
        }

        try {
            [$prompt, $reply] = $this->restore($turn, (string) $last->model_call_id);
        } catch (InvalidArgumentException|ModelNotFoundException|UnsupportedFormatVersion) {
            return $steps->pendingTools();
        }

        return $steps->unfinished((int) $last->seq, array_map(fn (ToolCall $call) => $call->name, TurnAnswer::calls($prompt, $reply, (int) $last->seq)));
    }

    /**
     * Rozhovor a odpověď posledního uloženého kroku ze záznamu volání modelu.
     *
     * @return array{Prompt, Reply}
     *
     * @throws InvalidArgumentException|ModelNotFoundException|UnsupportedFormatVersion když záznam chybí nebo ho kodek nepřečte
     */
    private function restore(AssistantTurn $turn, string $modelCallId): array
    {
        $call = CompanyContext::run($turn->companyId, fn () => ModelCalls::restore($modelCallId));

        return [$call->prompt, $call->reply ?? throw new InvalidArgumentException("Záznam volání {$modelCallId} nemá odpověď.")];
    }

    /**
     * Obnovený tah pokračuje s nástroji z uloženého volání modelu. Když katalog některý z nich po
     * nasazení už nemá (přejmenování #800), Bára by dál volala jména, která neexistují, a uložené
     * rozhodnutí brány by provedení shodilo; vynucená odpověď volá nástroj ze svého schématu. Takový
     * tah nejde věrně dokončit: končí zálohou jako každý záznam, který nejde obnovit, a nic se
     * neprovede naslepo. Hotové tahy se znovu neběží, staré jméno v jejich krocích je jen historie.
     *
     * @throws InvalidArgumentException když katalog některý nástroj uloženého volání nemá
     */
    private function requireCatalogued(Prompt $prompt): void
    {
        $names = array_map(fn (Tool $tool) => $tool->name, $prompt->tools);
        $gone = array_diff($prompt->outputSchema === null ? $names : [...$names, $prompt->outputSchema->name], $this->tools->names());

        if ($gone !== []) {
            throw new InvalidArgumentException('Nástroje uloženého volání už katalog nemá: '.implode(', ', $gone).'.');
        }
    }
}
