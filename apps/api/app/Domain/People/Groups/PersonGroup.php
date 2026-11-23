<?php

namespace App\Domain\People\Groups;

/**
 * Skupina lidí (CONTEXT: Skupina): pevně daná vlastnost, kterou parťák pozná sám a řemeslník ji
 * neudržuje. Na skupinu míří rozsah dohody (`rule_versions.scope_type = group`, #259).
 * Jen hodnota bez chování, jako role; kdo do skupiny patří, počítá {@see PersonGroups}.
 */
enum PersonGroup: string
{
    case Regular = 'regular';
    case New = 'new';
}
