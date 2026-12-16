<?php

namespace App\Domain\Assistant\InitiatedMessage\Writing;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr psaní zákazníkovi z `write_customer` podle režimu tahu (pod {@see AssistantServiceProvider::CUSTOMER_WRITINGS},
 * #1997). Režimy nástroje jsou jména modulů: nový režim = modul v podsložce `Writing/<Režim>` a registrace pod tagem.
 *
 * @extends NamedRegistry<CustomerWriting>
 */
final class CustomerWritings extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Psaní zákazníkovi';
    }

    protected function type(): string
    {
        return CustomerWriting::class;
    }
}
