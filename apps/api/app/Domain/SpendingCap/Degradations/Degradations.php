<?php

namespace App\Domain\SpendingCap\Degradations;

// TODO(#1119): port přestěhovat do App\Domain\SpendingCap (teď leží u stráží podnětů Hlídače).
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap\SpendingCap;
use App\Domain\SpendingCap\SpendingCapServiceProvider;
use App\Support\Registry\NamedRegistry;
use App\Support\Tenancy\CompanyContext;

/**
 * Registr funkcí, které nad stropem útraty šetří (pod {@see SpendingCapServiceProvider::DEGRADATIONS}).
 * Stav stropu čte jen z portu {@see SpendingCap}, vlastní výpočet útraty nemá.
 *
 * @extends NamedRegistry<Degradation>
 */
final class Degradations extends NamedRegistry
{
    /** @param  iterable<mixed>  $items */
    public function __construct(iterable $items, private readonly SpendingCap $cap)
    {
        parent::__construct($items);
    }

    /**
     * Smí funkce `$name` pro firmu teď volat model? Krátké čtení z databáze v kontextu firmy,
     * žádné volání ven; volající se ptá těsně před modelem, ne předem pro celý běh.
     */
    public function runs(string $name, string $companyId): bool
    {
        $degradation = $this->get($name);

        return $degradation->runsAt(CompanyContext::run($companyId, fn () => $this->cap->state($companyId)));
    }

    protected function kind(): string
    {
        return 'Degradace nad stropem útraty';
    }

    protected function type(): string
    {
        return Degradation::class;
    }
}
