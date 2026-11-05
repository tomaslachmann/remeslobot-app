<?php

namespace App\Http\OpenApi\Units;

use App\Domain\Units\Unit;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\StringType;

/** Sdílený výčet pro klienta, ze stejné definice jako schémata krystalizace. */
final class UnitSchema
{
    public function __invoke(OpenApi $openApi): void
    {
        /** @var Schema $schema */
        $schema = Schema::fromType((new StringType)->enum(Unit::values()));
        $openApi->components->addSchema('Unit', $schema);
    }
}
