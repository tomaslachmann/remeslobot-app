<?php

namespace App\Domain\Assistant;

use App\Domain\Assistant\Context\EmptyScript;
use App\Domain\Assistant\Context\MemoryRecall;
use App\Domain\Assistant\Context\NoMemories;
use App\Domain\Assistant\Context\Script;
use App\Domain\Assistant\Decisions\Execute\ExecuteDecision;
use App\Domain\Assistant\Decisions\GateDecision;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Decisions\Reject\RejectDecision;
use App\Domain\Assistant\Gate\ModeAllowlist\ModeAllowlistGate;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Modes\Customer\CustomerMode;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Subjects\Room\RoomTurnTrigger;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Events\EventsServiceProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Modul tahu parťáka (#29): režimy, subjekty, nástroje a rozhodnutí brány jako moduly
 * v registrech, spouštěč tahů z příchozích zpráv a dočasné implementace bran a vrstev
 * kontextu, které nahradí #104 (brána, scénář, katalog nástrojů) a #69 (paměť).
 */
final class AssistantServiceProvider extends ServiceProvider
{
    /** Režimy tahu ({@see TurnMode}). */
    public const string MODES = 'assistant.modes';

    /** Subjekty tahu ({@see TurnSubject}). */
    public const string SUBJECTS = 'assistant.subjects';

    /** Nástroje parťáka ({@see TurnTool}); katalog v1 přinese #104. */
    public const string TOOLS = 'assistant.tools';

    /** Rozhodnutí brány ({@see GateDecision}). */
    public const string DECISIONS = 'assistant.decisions';

    public function register(): void
    {
        $this->app->tag([CustomerMode::class], self::MODES);
        $this->app->tag([RoomTurnSubject::class], self::SUBJECTS);
        $this->app->tag([ExecuteDecision::class, RejectDecision::class], self::DECISIONS);

        $this->app->singleton(TurnModes::class, fn (Application $app) => new TurnModes($app->tagged(self::MODES)));
        $this->app->singleton(TurnTools::class, fn (Application $app) => new TurnTools($app->tagged(self::TOOLS)));
        TurnSubjects::bind($this->app, self::SUBJECTS);
        GateDecisions::bind($this->app, self::DECISIONS);

        $this->app->bind(ToolGate::class, ModeAllowlistGate::class);
        $this->app->bind(Script::class, EmptyScript::class);
        $this->app->bind(MemoryRecall::class, NoMemories::class);

        $this->app->tag([RoomTurnTrigger::class], EventsServiceProvider::CONSUMERS);
    }
}
