<?php

namespace App\Http\OpenApi\Rejections;

use Dedoc\Scramble\Support\ExceptionToResponseExtensions\ValidationExceptionToResponseExtension;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Type\Type;
use LogicException;

/**
 * Odpověď na `ValidationException` (422) s tělem jako odkazem na sdílené schéma `ValidationError`:
 * tvar validace je v kontraktu jednou, ať odpověď na validaci stojí sama, nebo vedle odmítnutí.
 * Tvar těla dodá Scramble, tady se jen přesune do `components/schemas`.
 */
final class ValidationErrorResponse extends ValidationExceptionToResponseExtension
{
    public function toResponse(Type $type): Response
    {
        $response = parent::toResponse($type);
        $body = $response instanceof Response ? $response->getContent('application/json') : null;
        if (! $response instanceof Response || ! $body instanceof Schema) {
            throw new LogicException('Scramble popsal odpověď na validaci jinak než odpovědí se schématem těla.');
        }

        /** @var Schema $shared */
        $shared = Schema::fromType((new RejectionSchemas($this->components))->validationError($body->type));

        return $response->setContent('application/json', $shared);
    }
}
