<?php

namespace App\Http\OpenApi\Units;

use App\Domain\Units\Unit;
use App\Http\OpenApi\Json\RawSchema;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Schema;

/** Sdílený výčet a značky pro klienta ze stejné definice jako schémata krystalizace. */
final class UnitSchema
{
    public function __invoke(OpenApi $openApi): void
    {
        $catalog = [];
        foreach (Unit::cases() as $unit) {
            $catalog[$unit->value] = ['label' => $unit->label(), 'documentCode' => $unit->documentCode()];
        }
        $json = json_encode(['type' => 'string', 'enum' => Unit::values(), 'x-unit-catalog' => $catalog], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        /** @var Schema $schema */
        $schema = Schema::fromType(new RawSchema($json));
        $openApi->components->addSchema('Unit', $schema);
    }
}
