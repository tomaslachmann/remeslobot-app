<?php

namespace App\Domain\People\Erasure;

use App\Domain\People\PeopleServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr kroků výmazu člověka (pod {@see PeopleServiceProvider::ERASURE_STEPS}): jedna doména, jeden krok.
 *
 * @extends NamedRegistry<ErasureStep>
 */
final class ErasureSteps extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Krok výmazu člověka';
    }

    protected function type(): string
    {
        return ErasureStep::class;
    }
}
