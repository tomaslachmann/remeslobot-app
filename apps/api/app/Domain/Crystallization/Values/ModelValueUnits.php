<?php

namespace App\Domain\Crystallization\Values;

/**
 * Druh hodnoty, který model čte a vrací v jiné jednotce, než v jaké ji drží blok (cena: model korunami podle
 * `App\Domain\Units\Money\MoneyInput`, blok, mobil a výpočty haléři; #2059). Převádí se jen na hranici s modelem:
 * výstup okna při čtení ({@see ValueKinds::fromModel()}) a blok v otázce průchodu ({@see ValueKinds::forModel()}).
 * Odpověď mobilu ani uložený blok převodem nejdou. Jádro se podle druhu nevětví; nový takový druh je implementace.
 */
interface ModelValueUnits extends ValueKind
{
    /**
     * Objekt hodnoty z výstupu modelu v jednotce bloku. Co převést nejde, vrátí tak, aby to {@see ValueKind::valid()}
     * neuznal.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function fromModel(array $data): array;

    /**
     * Objekt hodnoty z bloku v jednotce, ve které ji model čte a vrací.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function forModel(array $data): array;
}
