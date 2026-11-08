<?php

namespace App\Domain\Assistant\Modes\Tradesman\Thinking;

use App\Domain\Ai\Calls\ModelCalls;
use App\Domain\Ai\Calls\RecordedCall;
use App\Domain\Ai\StopReason;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Conversation\Kinds\EntryThinking;
use App\Support\Tenancy\CompanyContext;

/**
 * Co si parťák v tahu promýšlel (#705): text, který napsal před voláním nástrojů, a jak dlouho to
 * trvalo, od začátku tahu do začátku posledního volání modelu. Skládá se z deníku tahu, takže obnovený
 * tah dostane totéž. O tom, co je přemýšlení, rozhoduje jen volání nástroje, ne obsah textu
 * (ADR 0041). Záznam volání, který nejde přečíst, ve stopě chybí, odpověď tím neutrpí.
 */
final readonly class TurnThinking
{
    private const string SEPARATOR = "\n\n";

    public function __construct(private TurnJournal $journal) {}

    /** `null` = tah nástroj nevolal, nebo před ním nic nenapsal. */
    public function of(AssistantTurn $turn): ?EntryThinking
    {
        $steps = $this->journal->steps($turn);
        // I poslední odpověď: tah, který došel na strop nástrojů, končí voláním nástroje a její text je přemýšlení.
        $calls = $steps->replyCallIds();
        $texts = $calls === [] ? [] : CompanyContext::run($turn->companyId, fn () => array_filter(array_map($this->text(...), ModelCalls::readable(...$calls)), fn (string $text) => $text !== ''));

        if ($texts === []) {
            return null;
        }
        $until = $steps->lastCallStartedAt() ?? $turn->startedAt;

        return new EntryThinking(implode(self::SEPARATOR, $texts), max(0, (int) round($turn->startedAt->diffInMilliseconds($until))));
    }

    /** Text volání, které skončilo voláním nástroje (stejné kritérium jako relé); jinak prázdný. */
    private function text(RecordedCall $call): string
    {
        return $call->reply?->stopReason === StopReason::ToolCall ? trim($call->reply->text()) : '';
    }
}
