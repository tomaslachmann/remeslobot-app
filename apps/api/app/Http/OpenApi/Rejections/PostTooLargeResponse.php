<?php

namespace App\Http\OpenApi\Rejections;

use App\Http\Responses\PostTooLarge;
use Dedoc\Scramble\Extensions\ExceptionToResponseExtension;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use Illuminate\Http\Exceptions\PostTooLargeException;

/**
 * Odpověď 413 na příliš velký požadavek ({@see PostTooLarge}) s tělem odmítnutí (`Rejection`).
 * Popíše ji operace, jejíž kontroler `PostTooLargeException` uvádí v `@throws` (nahrávání souboru).
 */
final class PostTooLargeResponse extends ExceptionToResponseExtension
{
    public function shouldHandle(Type $type): bool
    {
        return $type instanceof ObjectType && $type->isInstanceOf(PostTooLargeException::class);
    }

    public function toResponse(Type $type): Response
    {
        return Response::make(PostTooLarge::STATUS)
            ->setDescription('Požadavek je větší, než server přijme: odmítnutí `file_too_large`.')
            ->setContent('application/json', Schema::fromType((new RejectionSchemas($this->components))->rejection()));
    }
}
