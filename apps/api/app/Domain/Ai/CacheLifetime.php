<?php

namespace App\Domain\Ai;

/**
 * Jak dlouho má smysl držet segment stabilního prefixu v cache. `Short` stačí mezi tahy
 * v jednom rozhovoru, `Long` se vyplatí u vrstvy 4 (firma), která se mezi tahy nemění
 * (návrh `system-nad-agentem.md` §1.6). Konkrétní dobu a tvar pole v requestu určuje
 * překladač; doména zná jen tuto vlastnost.
 */
enum CacheLifetime: string
{
    case Short = 'short';
    case Long = 'long';
}
