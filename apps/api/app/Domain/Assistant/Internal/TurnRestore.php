<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Ai\Calls\ModelCalls;
use App\Domain\Ai\Canonical\UnsupportedFormatVersion;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

/**
 * Rozpracovaný tah ze záznamu volání modelu ({@see TurnLoop}): rozhovor a odpověď posledního kroku
 * `model_reply`, ze kterých tah pokračuje, a co z té odpovědi zůstalo neprovedené, když tah končí zálohou.
 * Z téhož rozhovoru i volání nástroje, která v tahu skončila bez chyby, se vstupem ({@see succeededCalls()}).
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
     * Volání nástroje `$toolName`, která tah poslal a která skončila bez chyby, se vstupem, jak je model poslal
     * (#1179). Viz {@see succeeded()}.
     *
     * @return list<ToolCall>
     */
    public function succeededCalls(AssistantTurn $turn, string $toolName): array
    {
        $calls = array_map(fn (array $pair): ToolCall => $pair[0], $this->succeeded($turn));

        return array_values(array_filter($calls, fn (ToolCall $call) => $call->name === $toolName));
    }

    /**
     * Volání, která tah poslal a která skončila bez chyby, s výsledkem, jak ho model dostal, od nejstaršího (#1717):
     * rozhovor posledního uloženého kroku nese všechna dřívější volání tahu i jejich výsledky; paměť nástrojů
     * z dřívějších tahů je v něm jen textem, ne voláním. Volání z téže odpovědi, jejíž výsledek model ještě neviděl,
     * tu není. Záznam, který nejde obnovit, nedá nic.
     *
     * @return list<array{ToolCall, ToolResult}>
     */
    public function succeeded(AssistantTurn $turn): array
    {
        $prompt = $this->prompt($turn);
        $blocks = $prompt === null ? [] : array_merge([], ...array_map(fn ($message) => $message->content, $prompt->messages));
        $results = [];
        foreach ($blocks as $block) {
            if ($block instanceof ToolResult && ! $block->isError) {
                $results[$block->toolCallId] = $block;
            }
        }
        $calls = array_filter($blocks, fn ($block) => $block instanceof ToolCall && isset($results[$block->id]));

        return array_values(array_map(fn (ToolCall $call): array => [$call, $results[$call->id]], $calls));
    }

    /**
     * Rozhovor posledního uloženého kroku tahu, jak ho model dostal (#1717): systém i s pamětí nástrojů, kterou tah
     * opravdu měl, i když ji mezitím někdo smazal. `null`, když tah krok nemá nebo záznam nejde obnovit.
     */
    public function prompt(AssistantTurn $turn): ?Prompt
    {
        $last = $this->journal->steps($turn)->lastReply();
        try {
            return $last === null ? null : $this->restore($turn, (string) $last->model_call_id)[0];
        } catch (InvalidArgumentException|ModelNotFoundException|UnsupportedFormatVersion) {
            return null;
        }
    }

    /**
     * Volání nástroje `$toolName` pod klíčem idempotence `$callKey` ({@see TurnKey::call()}), jak ho model poslal, i vynucené
     * ({@see TurnAnswer::calls()}) z uložené odpovědi modelu, ve které přišlo ({@see TurnSteps::replyUnder()}). `null`, když tah
     * pod klíčem takové volání nemá (klíč odvozený z klíče volání, třeba šablona k odpovědi na kartě). Čte ho dispečer
     * u odpovědi, kterou zastavil režim „mluvím jen já“ (#1175): karta nese tvrzení volání.
     *
     * @throws InvalidArgumentException|ModelNotFoundException|UnsupportedFormatVersion když záznam odpovědi nejde obnovit
     */
    public function callUnder(AssistantTurn $turn, string $callKey, string $toolName): ?ToolCall
    {
        [$reply, $index] = $this->journal->steps($turn)->replyUnder($callKey, $toolName) ?? [null, 0];

        if ($reply === null) {
            return null;
        }
        [$prompt, $answer] = $this->restore($turn, (string) $reply->model_call_id);
        $call = TurnAnswer::calls($prompt, $answer, (int) $reply->seq)[$index] ?? null;

        return $call?->name === $toolName ? $call : null;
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
     * rozhodnutí brány by provedení shodilo. Vynucená odpověď nese nástroje režimu taky, i ten na
     * odpověď, jehož schéma nese (nástroj mimo režim brána nepustí). Takový tah nejde věrně dokončit:
     * končí zálohou jako každý záznam, který nejde obnovit, a nic se neprovede naslepo. Hotové tahy se
     * znovu neběží, staré jméno v jejich krocích je jen historie.
     *
     * @throws InvalidArgumentException když katalog některý nástroj uloženého volání nemá
     */
    private function requireCatalogued(Prompt $prompt): void
    {
        $gone = array_diff(array_map(fn (Tool $tool) => $tool->name, $prompt->tools), $this->tools->names());

        if ($gone !== []) {
            throw new InvalidArgumentException('Nástroje uloženého volání už katalog nemá: '.implode(', ', $gone).'.');
        }
    }
}
