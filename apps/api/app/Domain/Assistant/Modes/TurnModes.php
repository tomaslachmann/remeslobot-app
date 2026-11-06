<?php

namespace App\Domain\Assistant\Modes;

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
        $settings = $this->of($mode);
        UnsupportedModeSettings::assertMode($model, $settings->name(), $settings->thinking(), $settings->effort());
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
