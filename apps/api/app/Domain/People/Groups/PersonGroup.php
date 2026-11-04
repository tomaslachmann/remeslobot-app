<?php

namespace App\Domain\People\Groups;

/**
 * Skupina lidí (CONTEXT: Skupina): pevně daná vlastnost, kterou parťák pozná sám a řemeslník ji
 * neudržuje. Na skupinu míří rozsah dohody (`rule_versions.scope_type = group`, #259).
 * Jen hodnota bez chování, jako role. TODO(#260): výpočet, kdo do skupiny patří (stálý zákazník
 * má aspoň dvě zaplacené zakázky), přijde s vynucením dohod pro skupinu.
 */
enum PersonGroup: string
{
    case Regular = 'regular';
    case New = 'new';
}
