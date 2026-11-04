<?php

namespace App\Http\OpenApi\Blocks;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Conversation\Blocks\BlockType;
use App\Domain\Conversation\Blocks\BlockTypes;
use App\Http\OpenApi\Json\RawSchema;
use Dedoc\Scramble\Extensions\TypeToSchemaExtension;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use Illuminate\Support\Str;

/**
 * Pole s PHPDoc typem {@see ConversationBlock} popíše odkazem na schéma `ConversationBlock`:
 * `oneOf` bloků všech druhů z registru {@see BlockTypes} s rozlišením podle `type`. Každý druh má
 * vlastní schéma (`FreeTimeBlock`…), jehož `slots` je beze změny JSON Schema modulu druhu, tedy
 * totéž, proti čemu API sloty při zápisu ověřuje. Jádro druhy nezná: nový modul se v kontraktu
 * objeví sám.
 */
final class ConversationBlockToSchema extends TypeToSchemaExtension
{
    public const string UNION = 'ConversationBlock';

    public function shouldHandle(Type $type): bool
    {
        return $type instanceof ObjectType && is_a($type->name, ConversationBlock::class, true);
    }

    public function toSchema(Type $type): Reference
    {
        $union = new Reference('schemas', self::UNION, $this->components);
        if ($this->components->hasSchema(self::UNION)) {
            return $union;
        }

        $mapping = [];
        foreach (app(BlockTypes::class)->all() as $module) {
            $component = self::component($module->name());
            $this->add($component, self::variant($module));
            $mapping[$module->name()] = "#/components/schemas/{$component}";
        }
        $this->add(self::UNION, (string) json_encode([
            'description' => 'Blok v rozhovoru; druh je `type`, tvar `slots` určuje modul druhu.',
            'oneOf' => array_map(fn (string $ref) => ['$ref' => $ref], array_values($mapping)),
            'discriminator' => ['propertyName' => 'type', 'mapping' => $mapping],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $union;
    }

    /** Jméno schématu bloku druhu `$name` v kontraktu (`free_time` → `FreeTimeBlock`). */
    public static function component(string $name): string
    {
        return Str::studly($name).'Block';
    }

    /** Obal bloku druhu `$module` (`{type, slots}`), stejný striktní objekt, jaký dostává model. */
    private static function variant(BlockType $module): string
    {
        $type = (string) json_encode(['type' => 'string', 'enum' => [$module->name()]], JSON_THROW_ON_ERROR);

        return StrictSchema::objectJson(['type' => $type, 'slots' => $module->schema()]);
    }

    private function add(string $name, string $json): void
    {
        /** @var Schema $schema */
        $schema = Schema::fromType(new RawSchema($json));
        $this->components->addSchema($name, $schema);
    }
}
