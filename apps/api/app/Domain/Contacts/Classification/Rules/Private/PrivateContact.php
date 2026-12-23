<?php

namespace App\Domain\Contacts\Classification\Rules\Private;

use App\Domain\Contacts\Classification\ClassificationRule;

final class PrivateContact implements ClassificationRule
{
    public function name(): string
    {
        return 'private';
    }

    public function accepts(array $facts): bool
    {
        // Označené členem (u zákazníka jen po odpovědi „soukromý“), nebo z jeho kontaktů a ve firmě neznámé.
        return $facts['private'];
    }
}
