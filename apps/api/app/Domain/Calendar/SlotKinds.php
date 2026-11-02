<?php

namespace App\Domain\Calendar;

use InvalidArgumentException;
use LogicException;

/** Registrované druhy volných časů; nové druhy nepřidávají větve do výpočtu. */
final class SlotKinds
{
    /** @var array<string, SlotKind> */
    private array $kinds = [];

    /** @param iterable<SlotKind> $kinds */
    public function __construct(iterable $kinds)
    {
        foreach ($kinds as $kind) {
            $name = $kind->name();
            if (isset($this->kinds[$name])) {
                throw new LogicException("Druh volného času {$name} je registrovaný vícekrát.");
            }
            $this->kinds[$name] = $kind;
        }
    }

    public function get(string $name): SlotKind
    {
        return $this->kinds[$name] ?? throw new InvalidArgumentException("Neznámý druh volného času {$name}.");
    }
}
