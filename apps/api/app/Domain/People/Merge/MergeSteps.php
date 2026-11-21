<?php

namespace App\Domain\People\Merge;

use App\Domain\People\PeopleServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr kroků sloučení lidí (pod {@see PeopleServiceProvider::MERGE_STEPS}): jedna doména, jeden krok.
 *
 * @extends NamedRegistry<MergeStep>
 */
final class MergeSteps extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Krok sloučení lidí';
    }

    protected function type(): string
    {
        return MergeStep::class;
    }
}
