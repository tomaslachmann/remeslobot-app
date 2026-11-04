<?php

namespace App\Http\OpenApi\Names\Registries;

use App\Domain\Proposals\Types\ProposalTypes;
use App\Http\OpenApi\Names\RegistryNames;

/** Druh návrhu z registru {@see ProposalTypes} (`type` ve výpisu návrhů). */
final class ProposalTypeName implements RegistryNames
{
    public static function names(): array
    {
        return app(ProposalTypes::class)->names();
    }
}
