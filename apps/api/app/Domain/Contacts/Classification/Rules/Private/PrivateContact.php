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
        // Výslovně potvrzené soukromé, u zákazníka jen po odpovědi „soukromý“.
        return $facts['private'];
    }
}
