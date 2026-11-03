<?php

namespace App\Domain\Files\Retention;

use App\Support\Registry\NamedRegistry;

/** @extends NamedRegistry<RetentionClass> */
final class RetentionClasses extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Retenční třída souboru';
    }

    protected function type(): string
    {
        return RetentionClass::class;
    }
}
