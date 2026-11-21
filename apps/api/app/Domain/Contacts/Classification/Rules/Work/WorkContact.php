<?php

namespace App\Domain\Contacts\Classification\Rules\Work;

use App\Domain\Contacts\Classification\ClassificationRule;

final class WorkContact implements ClassificationRule
{
    public function name(): string
    {
        return 'work';
    }

    public function accepts(array $facts): bool
    {
        return ! $facts['unresolved'] && ($facts['known'] || ! $facts['incomplete']);
    }
}
