<?php

namespace App\Http\OpenApi\Names\Registries;

use App\Domain\Users\Consents\Consents;
use App\Http\OpenApi\Names\RegistryNames;

/** Jméno povinného souhlasu z registru {@see Consents} (`consents[].name` při registraci). */
final class ConsentName implements RegistryNames
{
    public static function names(): array
    {
        return app(Consents::class)->names();
    }
}
