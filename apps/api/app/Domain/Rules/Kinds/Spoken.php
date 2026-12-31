<?php

namespace App\Domain\Rules\Kinds;

/**
 * Co Bára podle dohody dělá, jako kousek věty ve dvou tvarech (#2538): „Chceš, abych {wished}.“ a „Máme domluveno, že
 * {agreed}.“ Místo tvarů podle rodu parťáka a oslovení řemeslníka jsou značky `{a}`, `{sama}` a `{tě}`.
 */
final readonly class Spoken
{
    public function __construct(public string $wished, public string $agreed) {}
}
