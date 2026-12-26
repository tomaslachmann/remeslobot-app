<?php

namespace App\Domain\Assistant\Modes;

use App\Domain\Ai\ConfiguredModel;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Models;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\ToolTimes\ToolTimes;
use App\Domain\Assistant\ToolTimes\WrittenToolTimes;
use App\Domain\Rooms\Channels\Channels;
use App\Support\Registry\NamedRegistry;
use LogicException;

/**
 * Registr režimů tahu (pod {@see AssistantServiceProvider::MODES}). Chybou registrace je modul,
 * jehož jméno není hodnota režimu, který obsluhuje, kanál, který registr kanálů nezná (překlep
 * by tah tiše nespouštěl), a kanál místnosti, který spouští tah ve dvou režimech.
 *
 * @extends NamedRegistry<TurnMode>
 */
final class TurnModes extends NamedRegistry
{
    /** @var array<string, TurnMode> režim podle kanálu místnosti, který ho spouští */
    private array $bySource = [];

    /** Přepsání přemýšlení všech režimů (jen běh evalů); `null` = jako v režimu. */
    private ?Thinking $thinkingOverride = null;

    /** Přepsání úsilí všech režimů (jen běh evalů); `null` = jako v režimu. */
    private ?Effort $effortOverride = null;

    /** Přepsání modelu tahu všech režimů (jen běh evalů, `--model`); `null` = model režimu. */
    private ?string $modelOverride = null;

    /**
     * @param  iterable<mixed>  $modes
     */
    public function __construct(iterable $modes, Channels $channels, private readonly Models $models)
    {
        parent::__construct($modes);

        foreach ($this->all() as $mode) {
            if ($mode->name() !== $mode->mode()->value) {
                throw new LogicException(sprintf('Modul režimu %s má jméno %s.', $mode->mode()->value, $mode->name()));
            }

            foreach ($mode->sources() as $channel) {
                $channels->find($channel) ?? throw new LogicException("Režim {$mode->name()} spouští neznámý kanál {$channel}.");
                $taken = $this->bySource[$channel] ?? null;
                $this->bySource[$channel] = $taken === null ? $mode : throw new LogicException(
                    "Kanál {$channel} spouští tah v režimech {$taken->name()} i {$mode->name()}.",
                );
            }
        }
    }

    /**
     * Umí model každého režimu jeho přemýšlení a úsilí (návrh §1.7)? Kombinaci, kterou neumí, odmítne
     * start aplikace, ne až každý tah (#345): s `AI_MODEL=claude-sonnet-5-5` a režimem bez přemýšlení
     * by jinak každý tah tiše skončil zálohou. Každý režim se ověřuje proti svému modelu ({@see modelOf()}).
     *
     * Napřed ověří samotnou konfiguraci výchozího modelu: adaptivní přemýšlení s výchozím úsilím umí
     * každý model, takže když selže i to, je chyba v konfiguraci (ovladač, `AI_EFFORT`), ne v režimu.
     *
     * @throws UnsupportedModeSettings konfigurace nebo režim, jehož nastavení jeho model neumí
     */
    public function assertSupported(): void
    {
        try {
            $this->models->named(null)->assertSupports(Thinking::Adaptive);
        } catch (ModelFailed $e) {
            throw UnsupportedModeSettings::ofConfiguration($e);
        }

        foreach ($this->all() as $mode) {
            $this->assertModeSupported($mode->mode());
        }
    }

    /**
     * Vlastní model režimu musí aplikace znát ({@see ConfiguredModel::assertOwnModelPriced()}), a model
     * režimu musí umět jeho přemýšlení a úsilí. Hláška jmenuje proměnnou, kterou jde model změnit.
     *
     * @throws UnsupportedModeSettings
     */
    public function assertModeSupported(AssistantMode $mode): void
    {
        $configured = $this->modelOverride === null ? $this->configured($mode) : null;

        UnsupportedModeSettings::assertMode($mode->value, $configured?->modelVariables() ?? '--model', function () use ($mode, $configured): void {
            $configured?->assertOwnModelPriced();
            $this->modelOf($mode)->assertSupports($this->thinkingOf($mode), $this->effortOf($mode));
        });
    }

    /**
     * Port modelu, na kterém běží tah v režimu: přepsání z evalu, jinak vlastní model režimu
     * z `ai.modes.<režim>.model` (`AI_<REŽIM>_MODEL`), bez něj `ai.model`. Volání stranou jdou na výchozí model, ne sem.
     */
    public function modelOf(AssistantMode $mode): Model
    {
        return $this->modelOverride !== null ? $this->models->named($this->modelOverride) : $this->configured($mode)->port();
    }

    /**
     * Režimy, které běží na vlastním modelu, ne na `ai.model` (pro výpis a report evalu).
     *
     * @return array<string, string> jméno režimu => ID modelu; s přepsáním modelu žádný
     */
    public function ownModels(): array
    {
        $own = [];
        foreach ($this->modelOverride === null ? $this->all() : [] as $mode) {
            $id = $this->configured($mode->mode())->ownId();
            if ($id !== null) {
                $own[$mode->name()] = $id;
            }
        }

        return $own;
    }

    /**
     * Přepíše přemýšlení, úsilí a model tahu všech režimů, aby šel porovnat model tahu
     * (`evals:run --thinking --effort --model`). Aplikace to nevolá; `null` nechá nastavení režimu.
     */
    public function override(?Thinking $thinking, ?Effort $effort, ?string $model = null): void
    {
        [$this->thinkingOverride, $this->effortOverride, $this->modelOverride] = [$thinking, $effort, $model];
    }

    public function thinkingOverride(): ?Thinking
    {
        return $this->thinkingOverride;
    }

    public function effortOverride(): ?Effort
    {
        return $this->effortOverride;
    }

    /**
     * Přemýšlení levného volání stranou (kontrola tvrzení, shoda pisatele #478; návrh §2.2): bez přemýšlení. V evalech
     * platí přepsání (`evals:run --thinking`), jinak by model, který `off` neumí, padal ve volání stranou.
     */
    public function sideCallThinking(): Thinking
    {
        return $this->thinkingOverride ?? Thinking::Off;
    }

    /** Úsilí levného volání stranou ({@see sideCallThinking()}): nízké, v evalech přepsání (`evals:run --effort`). */
    public function sideCallEffort(): Effort
    {
        return $this->effortOverride ?? Effort::Low;
    }

    /** Přemýšlení tahu v režimu: přepsání, jinak nastavení režimu. */
    public function thinkingOf(AssistantMode $mode): Thinking
    {
        return $this->thinkingOverride ?? $this->of($mode)->thinking();
    }

    /** Úsilí tahu v režimu: přepsání, jinak `$raised` (zvýšení volajícího), jinak nastavení režimu. */
    public function effortOf(AssistantMode $mode, ?Effort $raised = null): ?Effort
    {
        return $this->effortOverride ?? $raised ?? $this->of($mode)->effort();
    }

    /** Podoba časů ve výsledcích nástrojů tahu v režimu: psaná, pokud si režim neřekne jinou ({@see SpeaksTimes}). */
    public function toolTimesOf(AssistantMode $mode): ToolTimes
    {
        $module = $this->of($mode);

        return $module instanceof SpeaksTimes ? $module->toolTimes() : new WrittenToolTimes;
    }

    public function of(AssistantMode $mode): TurnMode
    {
        return $this->get($mode->value);
    }

    /** Režim, ve kterém příchozí zpráva místnosti tímto kanálem spouští tah, nebo `null`. */
    public function forSource(string $channel): ?TurnMode
    {
        return $this->bySource[$channel] ?? null;
    }

    private function configured(AssistantMode $mode): ConfiguredModel
    {
        return $this->models->configured("ai.modes.{$mode->value}", $mode->envPrefix());
    }

    protected function kind(): string
    {
        return 'Režim tahu';
    }

    protected function type(): string
    {
        return TurnMode::class;
    }
}
