<?php

namespace App\Http\OpenApi\Names;

use Dedoc\Scramble\Extensions\TypeToSchemaExtension;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;

/**
 * Pole s PHPDoc typem {@see RegistryNames} popíše v kontraktu jako řetězec s výčtem jmen
 * z registru (#336), ve stejném tvaru, jaký Scramble píše pro `Rule::in` v požadavku.
 * Jádro jména nezná: nová skupina jmen je nová třída v `Registries/`.
 */
final class RegistryNamesToSchema extends TypeToSchemaExtension
{
    public function shouldHandle(Type $type): bool
    {
        return $type instanceof ObjectType && is_a($type->name, RegistryNames::class, true);
    }

    /** @param  ObjectType  $type */
    public function toSchema(Type $type): StringType
    {
        /** @var class-string<RegistryNames> $names */
        $names = $type->name;

        return (new StringType)->enum($names::names());
    }
}
