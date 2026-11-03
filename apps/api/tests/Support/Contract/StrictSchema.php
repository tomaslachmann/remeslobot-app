<?php

namespace Tests\Support\Contract;

use PHPUnit\Framework\Assert;
use stdClass;

/** Uzavírá odpověď v kopii kontraktu, včetně rekurzivních odkazů. */
final class StrictSchema
{
    private const IN_PLACE = ['allOf', 'anyOf', 'oneOf'];

    private const CONDITIONS = ['if', 'then', 'else'];

    private const CHILDREN = ['items', 'additionalProperties', 'contains', 'unevaluatedItems'];

    private const CHILD_LISTS = ['prefixItems'];

    private const CHILD_MAPS = ['properties', 'patternProperties'];

    /** @var array<string, string> */
    private array $recursive = [];

    /** @var array<string, string> */
    private array $origins = [];

    public function __construct(private stdClass $original, private stdClass $copy) {}

    public function close(mixed $schema): mixed
    {
        return $this->walk($schema, false, []);
    }

    /** @param list<string> $stack */
    private function walk(mixed $schema, bool $inPlace, array $stack): mixed
    {
        if (! $schema instanceof stdClass) {
            return $schema;
        }
        $schema = clone $schema;
        $ref = $schema->{'$ref'} ?? null;
        if (is_string($ref) && str_starts_with($ref, '#/')) {
            if (in_array($ref, $stack, true)) {
                $schema->{'$ref'} = $this->recursiveReference($ref, $inPlace);
            } else {
                unset($schema->{'$ref'});
                $schema->allOf = [...(is_array($schema->allOf ?? null) ? $schema->allOf : []), JsonPointer::resolve($this->original, $ref)];
                $stack = [...$stack, $ref];
            }
        }
        foreach (self::IN_PLACE as $key) {
            if (is_array($schema->{$key} ?? null)) {
                $schema->{$key} = array_map(fn (mixed $item) => $this->walk($item, true, $stack), $schema->{$key});
            }
        }
        foreach (self::CONDITIONS as $key) {
            if (isset($schema->{$key})) {
                $schema->{$key} = $this->walk($schema->{$key}, true, $stack);
            }
        }
        foreach (self::CHILDREN as $key) {
            if (isset($schema->{$key})) {
                $schema->{$key} = $this->walk($schema->{$key}, false, $stack);
            }
        }
        foreach (self::CHILD_LISTS as $key) {
            if (is_array($schema->{$key} ?? null)) {
                $schema->{$key} = array_map(fn (mixed $item) => $this->walk($item, false, $stack), $schema->{$key});
            }
        }
        foreach (self::CHILD_MAPS as $key) {
            if (($schema->{$key} ?? null) instanceof stdClass) {
                $map = new stdClass;
                foreach ((array) $schema->{$key} as $name => $child) {
                    $map->{$name} = $this->walk($child, false, $stack);
                }
                $schema->{$key} = $map;
            }
        }
        if (! $inPlace && $this->hasObjectShape($schema) && ! isset($schema->additionalProperties) && ! isset($schema->unevaluatedProperties)) {
            $schema->unevaluatedProperties = false;
        }

        return $schema;
    }

    /** @param list<string> $seen */
    private function hasObjectShape(stdClass $schema, array $seen = []): bool
    {
        if (isset($schema->properties) || isset($schema->patternProperties)) {
            return true;
        }
        $ref = $schema->{'$ref'} ?? null;
        if (is_string($ref) && str_starts_with($ref, '#/') && ! in_array($ref, $seen, true)) {
            $target = JsonPointer::resolve($this->original, $this->origins[$ref] ?? $ref);
            if ($target instanceof stdClass && $this->hasObjectShape($target, [...$seen, $ref])) {
                return true;
            }
        }
        foreach (self::IN_PLACE as $key) {
            if (! is_array($schema->{$key} ?? null)) {
                continue;
            }
            foreach ($schema->{$key} as $item) {
                if ($item instanceof stdClass && $this->hasObjectShape($item, $seen)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function recursiveReference(string $ref, bool $inPlace): string
    {
        $cacheKey = ($inPlace ? 'open:' : 'closed:').$ref;
        if (! isset($this->recursive[$cacheKey])) {
            $this->copy->components ??= new stdClass;
            $components = $this->copy->components;
            Assert::assertInstanceOf(stdClass::class, $components);
            $components->schemas ??= new stdClass;
            $schemas = $components->schemas;
            Assert::assertInstanceOf(stdClass::class, $schemas);
            $base = '__strict_'.sha1($cacheKey);
            $name = $base;
            while (property_exists($schemas, $name)) {
                $name .= '_';
            }
            $this->recursive[$cacheKey] = $name;
            $this->origins['#/components/schemas/'.$name] = $ref;
            // In-place větve musí zůstat otevřené, aby rodič uzavřel všechny jejich vlastnosti společně.
            // Samostatné potomky uzavírá vlastní kopie, včetně dalších úrovní rekurze.
            // Název se uloží před průchodem: další výskyt cyklu už jen odkáže na stejnou kopii.
            $schemas->{$name} = new stdClass;
            $schemas->{$name} = $this->walk(JsonPointer::resolve($this->original, $ref), $inPlace, [$ref]);
        }

        return '#/components/schemas/'.$this->recursive[$cacheKey];
    }
}
