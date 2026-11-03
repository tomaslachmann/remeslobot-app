<?php

namespace App\Http\OpenApi\Rejections;

use Dedoc\Scramble\Support\Generator\Combined\AnyOf;
use Dedoc\Scramble\Support\Generator\MediaType;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\Type;

/**
 * Varianty těla JSON odpovědí s jedním stavem: odmítnutí a validace jako odkazy na sdílená
 * schémata, každá varianta jednou. Popis odpovědi se skládá z variant, které v ní opravdu jsou.
 */
final readonly class BodyVariants
{
    private const array DESCRIPTIONS = [
        RejectionSchemas::VALIDATION_ERROR => 'neplatný vstup (`errors`)',
        RejectionSchemas::REJECTION => 'odmítnutí s kódem (`code`)',
    ];

    /** @param  list<Type>  $types */
    private function __construct(private array $types, private RejectionSchemas $schemas) {}

    /** @param  list<Response>  $responses */
    public static function of(array $responses, RejectionSchemas $schemas): self
    {
        $types = [];
        foreach ($responses as $response) {
            array_push($types, ...self::alternatives(self::body($response)));
        }

        return new self($types, $schemas);
    }

    public function rejects(): bool
    {
        return collect($this->types)->contains(RejectionSchemas::isRejection(...));
    }

    /** Tělo odpovědi: jediná varianta, nebo `anyOf` všech. */
    public function withRejection(): Type
    {
        $types = $this->variants();
        if (count($types) === 1) {
            return $types[0];
        }
        $anyOf = new AnyOf;
        $anyOf->setItems($types);

        return $anyOf;
    }

    /** Popis podle variant, které v odpovědi opravdu jsou. */
    public function description(): string
    {
        $parts = array_map(fn (Type $type) => self::DESCRIPTIONS[self::sharedName($type) ?? ''] ?? null, $this->variants());

        return ucfirst(implode(' nebo ', array_values(array_unique(array_filter($parts))))).'.';
    }

    /**
     * Každá varianta jednou, odmítnutí a validace jako odkazy na sdílená schémata;
     * odmítnutí na konci, i když ho Scramble z kódu neodvodil.
     *
     * @return non-empty-list<Type>
     */
    private function variants(): array
    {
        $types = [];
        foreach ($this->types as $type) {
            $shared = $this->schemas->shared($type);
            $types[json_encode($shared->toArray(), JSON_THROW_ON_ERROR)] = $shared;
        }
        $types = array_filter($types, fn (Type $type) => self::sharedName($type) !== RejectionSchemas::REJECTION);

        return [...array_values($types), $this->schemas->rejection()];
    }

    private static function body(Response $response): ?Type
    {
        $content = $response->content['application/json'] ?? null;
        $content = $content instanceof MediaType ? $content->schema : $content;

        return $content instanceof Schema ? $content->type : $content;
    }

    /** @return list<Type> */
    private static function alternatives(?Type $body): array
    {
        if ($body instanceof AnyOf) {
            /** @var list<Type> $items */
            $items = $body->items;

            return $items;
        }

        return $body === null ? [] : [$body];
    }

    private static function sharedName(Type $type): ?string
    {
        return $type instanceof Reference && $type->referenceType === 'schemas' ? $type->fullName : null;
    }
}
