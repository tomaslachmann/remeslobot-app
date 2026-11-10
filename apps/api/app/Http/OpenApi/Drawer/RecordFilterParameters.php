<?php

namespace App\Http\OpenApi\Drawer;

use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordKinds;
use App\Http\Requests\Drawer\DrawerRecordsRequest;
use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\RouteInfo;
use ReflectionNamedType;

/**
 * Filtry výpisu záznamů šuplíku (#912) popíše v kontraktu jako parametry dotazu `filters[pole]`
 * u každé routy, která bere {@see DrawerRecordsRequest}. Pole bere z registru druhů (sjednocení
 * polí všech druhů), takže se nový druh nebo filtr do kontraktu dostane registrací.
 *
 * Je to tady, ne v pravidlech požadavku: pravidlo s typem by filtr odmítlo dřív než registr
 * a stejná chyba by měla dva tvary. Filtry ověřuje jen registr (`invalid_record_filter`).
 */
final class RecordFilterParameters extends OperationExtension
{
    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        if (! self::listsRecords($routeInfo)) {
            return;
        }

        $fields = array_values(array_unique(array_merge(...array_map(fn (RecordKind $kind) => $kind->filters()->fields(), app(RecordKinds::class)->all()))));

        $operation->addParameters(array_map(function (string $field): Parameter {
            $parameter = new Parameter("filters[{$field}]", 'query');
            /** @var Schema $schema */
            $schema = Schema::fromType(new StringType);

            return $parameter->setSchema($schema);
        }, $fields));
    }

    private static function listsRecords(RouteInfo $route): bool
    {
        foreach ($route->reflectionAction()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && $type->getName() === DrawerRecordsRequest::class) {
                return true;
            }
        }

        return false;
    }
}
