<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Rules\Defaults\DefaultAgreements;

/**
 * Druh, který nové firmě dodá výchozí dohody ({@see DefaultAgreements}, ADR 0044, dodatek 5. 12. 2026): zakladatel
 * „vse je dohoda my jen dodame defaulty“. Výchozí stav je dohoda, kterou firma vidí a změní, ne konstanta v kódu.
 */
interface ProvidesDefaults extends RuleKind
{
    /**
     * Výchozí dohody nové firmy: typ rozsahu (bez ID, tedy firma) a parametry, které druh ověří při zápisu.
     *
     * @return list<array{scope_type: string, params: array<string, mixed>}>
     */
    public function defaults(): array;
}
