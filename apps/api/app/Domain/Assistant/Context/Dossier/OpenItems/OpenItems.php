<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Support\Registry\NamedRegistry;
use Carbon\CarbonImmutable;

/**
 * Registr otevřených věcí složky (pod {@see AssistantServiceProvider::OPEN_ITEMS}): každý modul
 * agregátu přispěje svou částí pod svým jménem.
 *
 * @phpstan-import-type Focus from DossierSubject
 *
 * @extends NamedRegistry<OpenItemSource>
 */
final class OpenItems extends NamedRegistry
{
    /**
     * Otevřené věci subjektu po částech; část, která nic nemá, ve složce chybí.
     *
     * @param  Focus  $focus
     * @return array<string, list<array<string, mixed>>>
     */
    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        $parts = [];
        foreach ($this->all() as $source) {
            $items = $source->of($focus, $now, $limit);
            if ($items !== []) {
                $parts[$source->name()] = $items;
            }
        }

        return $parts;
    }

    protected function kind(): string
    {
        return 'Zdroj otevřených věcí';
    }

    protected function type(): string
    {
        return OpenItemSource::class;
    }
}
