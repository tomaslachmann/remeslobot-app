<?php

namespace App\Http\OpenApi\Json;

use Dedoc\Scramble\Extensions\TypeToSchemaExtension;
use Dedoc\Scramble\Support\Generator\Combined\AnyOf;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\BooleanType;
use Dedoc\Scramble\Support\Generator\Types\NullType;
use Dedoc\Scramble\Support\Generator\Types\NumberType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType as ObjectSchema;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;

/**
 * Pole s PHPDoc typem {@see JsonObject} popíše odkazem na sdílené schéma `JsonObject`: objekt,
 * jehož hodnoty jsou `JsonValue` (řetězec, číslo, logická hodnota, null, objekt, nebo seznam
 * těchto hodnot kromě seznamu). Rekurze vede jen přes objekt: generovaný klient v TypeScriptu
 * neumí typ, který se na sebe odkazuje přes seznam (`TS2502`), proto seznam přímo v seznamu
 * kontrakt nepopisuje a obsah návrhů ho nemá.
 */
final class JsonObjectToSchema extends TypeToSchemaExtension
{
    private const string OBJECT = 'JsonObject';

    private const string VALUE = 'JsonValue';

    public function shouldHandle(Type $type): bool
    {
        return $type instanceof ObjectType && is_a($type->name, JsonObject::class, true);
    }

    public function toSchema(Type $type): Reference
    {
        $object = new Reference('schemas', self::OBJECT, $this->components);
        if ($this->components->hasSchema(self::OBJECT)) {
            return $object;
        }

        $map = new ObjectSchema;
        $map->additionalProperties(new Reference('schemas', self::VALUE, $this->components));
        $map->setDescription('Objekt JSON, jehož tvar určuje modul (druh návrhu, obsah otázky).');
        $this->add(self::OBJECT, $map);

        $list = new ArrayType;
        $list->setItems(self::anyOf(self::scalars($object)));
        $this->add(self::VALUE, self::anyOf([...self::scalars($object), $list])->setDescription('Hodnota JSON v objektu.'));

        return $object;
    }

    /** @return list<OpenApiType> */
    private static function scalars(Reference $object): array
    {
        return [new StringType, new NumberType, new BooleanType, new NullType, $object];
    }

    /** @param  list<OpenApiType>  $items */
    private static function anyOf(array $items): AnyOf
    {
        $any = new AnyOf;
        $any->setItems($items);

        return $any;
    }

    private function add(string $name, OpenApiType $type): void
    {
        /** @var Schema $schema */
        $schema = Schema::fromType($type);
        $this->components->addSchema($name, $schema);
    }
}
