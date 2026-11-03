<?php

namespace App\Domain\Actions\Risk;

use App\Domain\Actions\ActionsServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr tříd rizika (pod {@see ActionsServiceProvider::RISK_CLASSES}).
 *
 * @extends NamedRegistry<RiskClass>
 */
final class RiskClasses extends NamedRegistry
{
    /**
     * Třídy, které typ deklaruje (implementuje jejich značku), v pořadí registru.
     *
     * @return list<RiskClass>
     */
    public function of(string $type): array
    {
        return array_values(array_filter($this->all(), fn (RiskClass $class) => array_filter(
            $class->markers(),
            fn (string $marker) => is_a($type, $marker, true),
        ) !== []));
    }

    protected function kind(): string
    {
        return 'Třída rizika';
    }

    protected function type(): string
    {
        return RiskClass::class;
    }
}
