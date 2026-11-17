<?php

namespace App\Domain\Crystallization\Values;

use App\Domain\Crystallization\CrystallizationServiceProvider;
use App\Domain\Crystallization\References\Reference;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Support\Registry\Named;

/**
 * Druh hodnoty slotu (osoba, nový člověk, položka ceníku, volná položka, číslo, jednotka, cena,
 * čas, den, druh termínu, text, smazání; návrh §3.2). Hodnota ve výstupu modelu je objekt
 * s diskriminátorem `kind` a poli druhu. Každý druh je modul v podsložce `Values/<Druh>`
 * registrovaný pod {@see CrystallizationServiceProvider::VALUE_KINDS}; jádro (schémata, převod
 * výstupu, stabilizátor) se podle druhu nevětví, najde modul podle `kind`.
 */
interface ValueKind extends Named
{
    /**
     * JSON Schema polí hodnoty kromě `kind`, v průniku strict omezení poskytovatelů: všechna pole
     * povinná, bez volitelných, `minimum` ani `pattern` (návrh §1.7).
     *
     * @return array<string, array<string, mixed>>
     */
    public function properties(): array;

    /**
     * Platí data hodnoty, která schéma nehlídá (neprázdné id, neprázdný text, povolená jednotka)? Neplatnou hodnotu
     * převod zahodí jako `invalid_value`. Tvar dne a času hlídají pravidla otázkou, ne tady.
     *
     * @param  array<string, mixed>  $data  objekt hodnoty včetně `kind`, který prošel schématem
     */
    public function valid(array $data): bool;

    /**
     * Hodnota slotu z platného objektu; `null` = slot se vyprázdní.
     *
     * @param  array<string, mixed>  $data  objekt hodnoty včetně `kind`
     */
    public function value(array $data): ?SlotValue;

    /** Smí hodnota do každého slotu bez ohledu na to, co slot bere (smazání)? */
    public function fitsEverySlot(): bool;

    /**
     * Odkaz na id z kontextu firmy (člověk, položka ceníku) s druhem, do kterého patří; `null`, když
     * hodnota na kontext neodkazuje. Okno diktátu podle něj zahodí odkaz, který modelu neposlalo.
     *
     * @param  array<string, mixed>  $data  objekt hodnoty včetně `kind`
     */
    public function reference(array $data): ?Reference;

    /**
     * Jak řemeslník řekl to, čím hodnota pojmenuje řádek bloku (položka); `null`, když řádek
     * nepojmenuje nebo jméno není. Otázka podle něj rozliší dva řádky.
     *
     * @param  array<string, mixed>  $data  objekt hodnoty včetně `kind`
     */
    public function rowName(array $data): ?string;
}
