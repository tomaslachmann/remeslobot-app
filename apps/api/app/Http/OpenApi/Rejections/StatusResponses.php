<?php

namespace App\Http\OpenApi\Rejections;

use Dedoc\Scramble\Support\Generator\MediaType;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\Type;

/**
 * Odpovědi operace s jedním stavem. Scramble nechá odkaz na `components/responses`
 * (validace) vedle odvozené odpovědi se stejným kódem; tady se sloučí do jedné.
 */
final class StatusResponses
{
    /**
     * Odpovědi s kódem, odkazy rozbalené.
     *
     * @return list<Response>
     */
    public static function of(Operation $operation, int $code): array
    {
        $responses = [];
        foreach ($operation->responses ?? [] as $item) {
            $response = $item instanceof Reference ? $item->resolve() : $item;
            if ($response instanceof Response && (string) $response->code === (string) $code) {
                $responses[] = $response;
            }
        }

        return $responses;
    }

    /**
     * Jedna odpověď s hlavičkami, odkazy a typy obsahu všech; tělo JSON je `$body`.
     *
     * @param  list<Response>  $responses
     */
    public static function merge(int $code, array $responses, Type $body, string $description): Response
    {
        $merged = Response::make($code)->setDescription($description);
        foreach ($responses as $response) {
            $merged->headers = array_merge($merged->headers, $response->headers);
            $merged->links = array_merge($merged->links, $response->links);
            $merged->content = array_merge($merged->content, $response->content);
        }

        /** @var Schema $schema */
        $schema = Schema::fromType($body);
        // Zachová příklady a kódování existujícího typu obsahu, vymění jen schéma.
        $media = $merged->content['application/json'] ?? null;
        $merged->content['application/json'] = $media instanceof MediaType ? (clone $media)->setSchema($schema) : $schema;

        return $merged;
    }

    /** Nahradí odpovědi s kódem jednou, na místě první z nich (jinak na konci). */
    public static function replace(Operation $operation, int $code, Response|Reference $replacement): void
    {
        $responses = [];
        $placed = false;
        foreach ($operation->responses ?? [] as $item) {
            $response = $item instanceof Reference ? $item->resolve() : $item;
            if (! $response instanceof Response || (string) $response->code !== (string) $code) {
                $responses[] = $item;
            } elseif (! $placed) {
                $responses[] = $replacement;
                $placed = true;
            }
        }
        if (! $placed) {
            $responses[] = $replacement;
        }
        $operation->responses = $responses;
    }
}
