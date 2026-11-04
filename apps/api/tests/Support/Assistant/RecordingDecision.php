<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Decisions\GateDecision;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use Illuminate\Contracts\Foundation\Application;
use LogicException;

/**
 * Rozhodnutí brány v testu: provede volání jako vázaný modul rozhodnutí a zapamatuje si výstup
 * nástroje (nebo brány) k id volání. Testy tak čtou výstup volání samotný, ne zprávu modelu, do
 * které tah přidává další data (zbývající volání, #398).
 */
final class RecordingDecision implements GateDecision
{
    /** @var array<string, ToolOutcome> výstup posledního provedení podle id volání */
    private static array $outputs = [];

    public function __construct(private readonly GateDecision $decision) {}

    /** Obalí všechna registrovaná rozhodnutí brány a smaže zapamatované výstupy. */
    public static function install(): void
    {
        self::$outputs = [];
        app()->singleton(GateDecisions::class, fn (Application $app) => new GateDecisions(array_map(
            fn (GateDecision $decision) => new self($decision),
            iterator_to_array($app->tagged(AssistantServiceProvider::DECISIONS), false),
        )));
    }

    /** Výstup volání `$callId` (po obnově tahu ten, který dostal model naposled). */
    public static function output(string $callId): ToolOutcome
    {
        return self::$outputs[$callId] ?? throw new LogicException("Volání {$callId} v tahu neproběhlo.");
    }

    /** Výstup posledního provedeného volání. */
    public static function last(): ToolOutcome
    {
        return self::$outputs[array_key_last(self::$outputs) ?? throw new LogicException('V tahu neproběhlo žádné volání.')];
    }

    public function name(): string
    {
        return $this->decision->name();
    }

    public function apply(ToolCall $call, ToolRun $run, GateVerdict $verdict): ToolOutcome
    {
        $outcome = $this->decision->apply($call, $run, $verdict);
        unset(self::$outputs[$call->id]);

        return self::$outputs[$call->id] = $outcome;
    }
}
