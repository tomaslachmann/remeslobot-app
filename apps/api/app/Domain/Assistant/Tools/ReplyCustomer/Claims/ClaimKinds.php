<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr druhů tvrzení (pod {@see AssistantServiceProvider::CLAIM_KINDS}). Druhy jsou na dvou stranách: zákazníka
 * (`reply_customer`) a řemeslníka ({@see ForTradesman}); nástroj bere jen druhy své strany.
 *
 * @extends NamedRegistry<ClaimKind>
 */
final class ClaimKinds extends NamedRegistry
{
    /**
     * Druhy jedné strany: řemeslníka (`$tradesman`), nebo zákazníka.
     *
     * @return list<ClaimKind>
     */
    public function side(bool $tradesman): array
    {
        return array_values(array_filter($this->all(), fn (ClaimKind $kind): bool => $kind instanceof ForTradesman === $tradesman));
    }

    /** Druh `$name` na straně řemeslníka (`$tradesman`), nebo zákazníka; druh druhé strany tu není. */
    public function onSide(string $name, bool $tradesman): ?ClaimKind
    {
        return array_find($this->side($tradesman), fn (ClaimKind $kind): bool => $kind->name() === $name);
    }

    protected function kind(): string
    {
        return 'Druh tvrzení';
    }

    protected function type(): string
    {
        return ClaimKind::class;
    }
}
