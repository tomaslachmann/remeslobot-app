<?php

namespace App\Domain\Assistant\Modes;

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
