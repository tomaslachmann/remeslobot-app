<?php

namespace App\Domain\Assistant\Fallbacks;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\FallbackReason;
use App\Support\Registry\NamedRegistry;
use LogicException;

/**
 * Registr důvodů zálohy (pod {@see AssistantServiceProvider::FALLBACKS}). Chybou registrace je
 * modul, jehož jméno není hodnota jeho důvodu, a důvod bez modulu.
 *
 * @extends NamedRegistry<TurnFallback>
 */
final class TurnFallbacks extends NamedRegistry
{
    /**
     * @param  iterable<mixed>  $fallbacks
     */
    public function __construct(iterable $fallbacks)
    {
        parent::__construct($fallbacks);

        foreach ($this->all() as $fallback) {
            if ($fallback->name() !== $fallback->reason()->value) {
                throw new LogicException(sprintf('Modul důvodu zálohy %s má jméno %s.', $fallback->reason()->value, $fallback->name()));
            }
        }
        $missing = array_diff(array_column(FallbackReason::cases(), 'value'), $this->names());

        if ($missing !== []) {
            throw new LogicException('Důvody zálohy bez modulu: '.implode(', ', $missing).'.');
        }
    }

    public function of(FallbackReason $reason): TurnFallback
    {
        return $this->get($reason->value);
    }

    protected function kind(): string
    {
        return 'Důvod zálohy';
    }

    protected function type(): string
    {
        return TurnFallback::class;
    }
}
