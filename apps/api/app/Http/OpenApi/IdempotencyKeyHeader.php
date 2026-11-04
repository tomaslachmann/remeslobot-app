<?php

namespace App\Http\OpenApi;

use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Routing\RouteMiddleware;
use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\RouteInfo;

/**
 * Povinnou hlavičku `Idempotency-Key` popíše u každé routy za {@see RequireIdempotencyKey}
 * (#170), ať je middleware zapsané jakkoli. Nová zápisová routa s middlewarem ji v kontraktu
 * dostane sama a klient z kontraktu ví, že ji musí poslat.
 */
final class IdempotencyKeyHeader extends OperationExtension
{
    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        if (! in_array(RequireIdempotencyKey::class, array_column(RouteMiddleware::of($routeInfo->route), 'class'), true)) {
            return;
        }

        $uuid = new StringType;
        $uuid->format('uuid');
        $header = new Parameter(RequireIdempotencyKey::HEADER, 'header');
        $header->required(true);
        /** @var Schema $schema */
        $schema = Schema::fromType($uuid);
        $header->setSchema($schema);
        $header->description('UUIDv7 z telefonu, stejný pro každé opakování téže akce. Opakovaný požadavek se stejným klíčem akci neprovede znovu a vrátí původní výsledek.');
        $operation->addParameters([$header]);
    }
}
