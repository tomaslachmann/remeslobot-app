<?php

namespace Tests\Support\Risk;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;

/**
 * Zápisový nástroj registrovaný jen v testu: provede jednu testovací akci třídy rizika přes
 * `Actions::run` za aktéra tahu. Třídu rizika bere z typu akce; návrh je odložený testovací příkaz
 * `test_command` k místnosti tahu.
 */
final class RiskTool implements TurnTool
{
    /** Zákazník, kterého se volání týká (rozsah povolení); `reset()` ho vynuluje. */
    public static ?string $person = null;

    /**
     * Typ, který nástroj bráně tvrdí místo typu akce, kterou doopravdy provede (chyba nástroje,
     * kterou má chytit strop verdiktu, #344); `null` = typ provedené akce. `reset()` ho vynuluje.
     *
     * @var class-string|null
     */
    public static ?string $claims = null;

    /**
     * Režimy nástroje místo výchozích (zákazník a řemeslník); `reset()` je vynuluje.
     *
     * @var list<AssistantMode>|null
     */
    public static ?array $modes = null;

    /** Ukončí volání tah ({@see ToolOutcome::$endsTurn})? `reset()` ho vynuluje. */
    public static bool $endsTurn = false;

    /**
     * @param  class-string<Action>  $action
     */
    public function __construct(
        private readonly string $name,
        private readonly string $action,
    ) {}

    /**
     * Zaregistruje nástroje `jméno => typ akce` vedle ostatních testovacích nástrojů.
     *
     * @param  array<string, class-string<Action>>  $tools
     */
    public static function register(array $tools): void
    {
        foreach ($tools as $name => $action) {
            app()->bind("test.risk_tool.{$name}", fn () => new self($name, $action));
            app()->tag(["test.risk_tool.{$name}"], AssistantServiceProvider::TOOLS);
        }
        app()->forgetInstance(TurnTools::class);
        self::reset();
    }

    /**
     * Vrátí statiky do výchozího stavu. Statiky přežijí test, proto je test, který je mění, vrací v `afterEach`
     * a test, který staví nástroj bez `register()`, volá tohle napřed (review #1937 S2).
     */
    public static function reset(): void
    {
        RiskActions::$executed = [];
        self::$person = null;
        self::$claims = null;
        self::$modes = null;
        self::$endsTurn = false;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function definition(): Tool
    {
        return new Tool($this->name, 'Testovací nástroj třídy rizika.', '{"type":"object","properties":{}}');
    }

    public function riskType(): string
    {
        return self::$claims ?? $this->action;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return self::$person;
    }

    public function defer(ToolCall $call, ToolRun $run): Deferral
    {
        return new Deferral(new SubjectRef(RoomSubject::NAME, $run->turn->subjectId), "Test: {$this->name}", new CommandCall('test_command', []));
    }

    public function modes(): array
    {
        return self::$modes ?? [AssistantMode::Customer, AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $result = app(Actions::class)->run($run->actor(), new ($this->action), $run->idempotencyKey);

        $outcome = ToolOutcome::fromAction($result, $result->ok() ? 'Hotovo.' : "Neprovedeno: {$result->reason}");

        return new ToolOutcome($outcome->text, $outcome->isError, $outcome->actionInvocationId, endsTurn: self::$endsTurn);
    }
}
