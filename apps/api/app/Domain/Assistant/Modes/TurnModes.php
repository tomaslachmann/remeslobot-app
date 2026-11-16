<?php

namespace App\Domain\Assistant\Modes;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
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

    /**
     * @param  iterable<mixed>  $modes
     */
    public function __construct(iterable $modes, Channels $channels)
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
     * Umí model z konfigurace přemýšlení a úsilí každého režimu (návrh §1.7)? Kombinaci, kterou
     * neumí, odmítne start aplikace, ne až každý tah (#345): s `AI_MODEL=claude-sonnet-5-5`
     * a režimem bez přemýšlení by jinak každý tah tiše skončil zálohou.
     *
     * Napřed ověří samotnou konfiguraci: adaptivní přemýšlení s výchozím úsilím umí každý model,
     * takže když selže i to, je chyba v konfiguraci (ovladač, `AI_EFFORT`), ne v režimu.
     *
     * @throws UnsupportedModeSettings konfigurace nebo režim, jehož nastavení model neumí
     */
    public function assertSupportedBy(Model $model): void
    {
        try {
            $model->assertSupports(Thinking::Adaptive);
        } catch (ModelFailed $e) {
            throw UnsupportedModeSettings::ofConfiguration($e);
        }

        foreach ($this->all() as $mode) {
            $this->assertModeSupportedBy($mode->mode(), $model);
        }
    }

    /** @throws UnsupportedModeSettings */
    public function assertModeSupportedBy(AssistantMode $mode, Model $model): void
    {
        UnsupportedModeSettings::assertMode($model, $mode->value, $this->thinkingOf($mode), $this->effortOf($mode));
    }

    /**
     * Přepíše přemýšlení a úsilí všech režimů, aby šel porovnat model tahu (`evals:run --thinking --effort`).
     * Aplikace to nevolá; `null` nechá nastavení režimu.
     */
    public function override(?Thinking $thinking, ?Effort $effort): void
    {
        [$this->thinkingOverride, $this->effortOverride] = [$thinking, $effort];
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

    public function of(AssistantMode $mode): TurnMode
    {
        return $this->get($mode->value);
    }

    /** Režim, ve kterém příchozí zpráva místnosti tímto kanálem spouští tah, nebo `null`. */
    public function forSource(string $channel): ?TurnMode
    {
        return $this->bySource[$channel] ?? null;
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
