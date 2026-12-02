<?php

namespace Tests\Support\Ci\Changes;

use Tests\Support\Ci\Changes\BlindFakeExceptions\BlindFakeExceptionsChange;
use Tests\Support\Ci\Changes\DataBesideCode\DataBesideCodeChange;
use Tests\Support\Ci\Changes\Evals\EvalsChange;
use Tests\Support\Ci\Changes\KeyedFiles\KeyedFileChange;
use Tests\Support\Ci\Changes\Migrations\MigrationChange;
use Tests\Support\Ci\Changes\OutsideApi\OutsideApiChange;
use Tests\Support\Ci\Changes\PhpCode\PhpCodeChange;
use Tests\Support\Ci\Changes\ReferencedData\ReferencedDataChange;
use Tests\Support\Ci\Changes\Routes\RouteChange;
use Tests\Support\Ci\Changes\ServiceProvider\ServiceProviderChange;
use Tests\Support\Ci\Changes\Views\ViewChange;
use Tests\Support\Ci\Changes\WholeSuite\WholeSuiteChange;

/** Pravidla výběru v pořadí: platí první, které soubor pokrývá; co žádné nepokryje, spustí celou sadu. */
final class ChangeRules
{
    /** @return list<ChangeRule> */
    public static function all(): array
    {
        return [
            new WholeSuiteChange,
            new OutsideApiChange,
            new EvalsChange,
            new BlindFakeExceptionsChange,
            new ServiceProviderChange,
            new PhpCodeChange,
            new RouteChange,
            new MigrationChange,
            new KeyedFileChange,
            new DataBesideCodeChange,
            new ViewChange,
            new ReferencedDataChange,
        ];
    }
}
