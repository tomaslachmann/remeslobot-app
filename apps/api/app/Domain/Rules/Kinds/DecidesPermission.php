<?php

namespace App\Domain\Rules\Kinds;

/**
 * Druh, jehož dohoda povoluje nebo zakazuje a drží ji kód, není to pokyn pro model (#56; zakladatel 25. 12. 2026:
 * „Dohody musi vsude fungovat stejne i hlidac, nebudeme lepit use case kód takto“). Co z ní model potřebuje vědět,
 * dostane spočítané (`AutonomyRules::forModel()`); její věta s „Řiď se tím“ se mu mezi dohodami nepředkládá, jinak se
 * ptá textem místo toho, aby úkon udělal nástrojem.
 */
interface DecidesPermission extends RuleKind {}
