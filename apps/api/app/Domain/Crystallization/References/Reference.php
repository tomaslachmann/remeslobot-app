<?php

namespace App\Domain\Crystallization\References;

/**
 * Odkaz hodnoty slotu na id z kontextu firmy: `$pool` je druh toho, na co odkazuje (člověk,
 * položka ceníku), `$id` je id v něm. Id člověka tak neprojde jako položka a naopak.
 */
final readonly class Reference
{
    public function __construct(public string $pool, public string $id) {}
}
