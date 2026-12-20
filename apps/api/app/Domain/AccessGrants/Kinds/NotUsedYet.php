<?php

namespace App\Domain\AccessGrants\Kinds;

use App\Domain\AccessGrants\AccessGrants;

/**
 * Značka druhu přístupu ({@see AccessKind}), který jde udělit, ale server z něj zatím nic nečte (kalendář: #498, kontakty:
 * #238). Udělený přístup pak Báře v {@see AccessGrants::overview()} nese pravdivý fakt `note`, ať netvrdí, že se do
 * kalendáře podívala nebo kontakty zná (#1635). Až druh čte, značka se odebere.
 */
interface NotUsedYet
{
    /** Pravdivý fakt pro Báru o udělení: je povolený, ale nic z něj zatím nechodí (krátký, jde do každého tahu). */
    public function note(): string;
}
