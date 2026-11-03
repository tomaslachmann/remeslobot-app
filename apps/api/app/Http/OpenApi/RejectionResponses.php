<?php

namespace App\Http\OpenApi;

use App\Domain\Actions\Rejection;
use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Support\Generator\Combined\AnyOf;
use Dedoc\Scramble\Support\Generator\MediaType;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Generator\Types\Type;
use Dedoc\Scramble\Support\RouteInfo;

/** Doplní odmítnutí odvozená ze stejné výjimky, kterou zpracuje HTTP handler. */
final class RejectionResponses extends OperationExtension
{
    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        $action = $routeInfo->getActionType();
        $exceptions = $action === null ? [] : $action->exceptions;
        $rejected = collect($exceptions)->contains(fn ($type) => $type->isInstanceOf(Rejection::class));
        $responses = [];
        $existing = null;
        /** @var list<Type> $schemas */
        $schemas = [];

        foreach ($operation->responses ?? [] as $item) {
            $response = $item instanceof Reference ? $item->resolve() : $item;
            if (! $response instanceof Response || (string) $response->code !== '422') {
                $responses[] = $item;

                continue;
            }
            // Zachová hlavičky, odkazy i další typy obsahu existující odpovědi.
            if ($existing === null) {
                $existing = clone $response;
            } else {
                $existing->headers = array_merge($existing->headers, $response->headers);
                $existing->links = array_merge($existing->links, $response->links);
                $existing->content = array_merge($existing->content, $response->content);
            }
            $schema = $response->content['application/json'] ?? null;
            $schema = $schema instanceof MediaType ? $schema->schema : $schema;
            if ($schema instanceof Schema) {
                $isRejection = self::containsCode($schema->type);
                $rejected = $rejected || $isRejection;
                // Běžné tělo odmítnutí zastoupí sdílené schéma; jiné varianty zachováme.
                if (! $isRejection || ! self::coveredByRejection($schema->type)) {
                    $schemas[] = $schema->type;
                }
            } elseif ($schema instanceof Reference) {
                $schemas[] = $schema;
            }
        }

        if (! $rejected) {
            return;
        }

        $components = $this->openApiTransformer->getComponents();
        if (! $components->hasSchema('Rejection')) {
            $body = new ObjectType;
            $body->addProperty('code', new StringType);
            $body->addProperty('message', new StringType);
            $body->addProperty('retry_after', (new IntegerType)->nullable(true));
            $body->setRequired(['code', 'message']);
            /** @var Schema $bodySchema */
            $bodySchema = Schema::fromType($body);
            $components->addSchema('Rejection', $bodySchema);
        }
        $schemas[] = new Reference('schemas', 'Rejection', $components);
        $schema = $schemas[0];
        if (count($schemas) > 1) {
            $schema = new AnyOf;
            $schema->setItems($schemas);
        }
        $response = $existing ?? new Response(422);
        $response->setDescription('Neplatný vstup nebo odmítnutí s kódem.');
        /** @var Schema $responseSchema */
        $responseSchema = Schema::fromType($schema);
        $media = $response->content['application/json'] ?? null;
        if ($media instanceof MediaType) {
            $media = clone $media;
            $media->schema = $responseSchema;
            $response->content['application/json'] = $media;
        } else {
            $response->setContent('application/json', $responseSchema);
        }
        $responses[] = $response;
        $operation->responses = $responses;
    }

    private static function coveredByRejection(Type $schema): bool
    {
        return $schema instanceof ObjectType
            && $schema->getProperty('code') instanceof StringType
            && $schema->getProperty('message') instanceof StringType
            && (! $schema->hasProperty('retry_after') || $schema->getProperty('retry_after') instanceof IntegerType)
            && $schema->additionalProperties === null
            && array_diff(array_keys($schema->properties), ['code', 'message', 'retry_after']) === [];
    }

    /** Scramble rozpozná i odpověď vrácenou z obalu výsledku akce, který výjimku zachytil. */
    private static function containsCode(Type $schema): bool
    {
        if ($schema instanceof ObjectType) {
            return $schema->hasProperty('code') && $schema->hasProperty('message');
        }

        if ($schema instanceof AnyOf) {
            return collect($schema->items)->contains(fn (Type $item) => self::containsCode($item));
        }

        return false;
    }
}
