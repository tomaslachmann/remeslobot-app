<?php

namespace App\Domain\Rules\Activities;

use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Rules\RulesServiceProvider;
use App\Support\Registry\Named;

/**
 * Volitelná činnost (CONTEXT: Činnost, ADR 0051): věc, kterou Bára dělá sama od sebe a kterou řemeslník umí pojmenovat
 * a vypnout. Modul patří doméně, která činnost dělá, a registruje se pod {@see RulesServiceProvider::ACTIVITIES}; dohodu
 * o ní drží druh `activity` a před prací se na ni zeptá {@see Activities::enabled()}.
 */
interface OptionalActivity extends Named
{
    /**
     * Typ akce, kterou činnost dává něco ven; o ní rozhodují dohody její oblasti.
     *
     * @return class-string
     */
    public function action(): string;

    /** Kanonická věta dohody, která činnost zapíná, nebo vypíná. */
    public function sentence(bool $enabled): string;

    /** Na kartě povolení v oblasti činnosti: povolení ji nezapne, protože je domluvené, že ji Bára sama nedělá. */
    public function staysOff(): string;

    /** Karta zrušení dohody, která činnost vypíná: samo zrušení ji nezapne. */
    public function endedOff(TradesmanAddress $address): string;

    /** Na kartě s víc dohodami najednou: co Bára bude dělat, když činnost platí. */
    public function does(TradesmanAddress $address): string;

    /** Tamtéž, vedle {@see self::does()}: výsledek činnosti dá Bára ven bez ptaní. */
    public function actsAlone(TradesmanAddress $address): string;

    /** Tamtéž: o činnosti Bára vědět nedává; věta řekne i to, kdy se přesto ozve. */
    public function staysSilent(TradesmanAddress $address): string;
}
