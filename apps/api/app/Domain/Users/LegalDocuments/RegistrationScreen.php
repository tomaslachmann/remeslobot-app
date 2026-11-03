<?php

namespace App\Domain\Users\LegalDocuments;

use App\Domain\Users\UsersServiceProvider;

/**
 * Právní dokument s krátkými texty obrazovky registrace: znění políček, u kterých uživatel
 * souhlasy odškrtl. Ke každému přijatému souhlasu se ukládá i jeho verze a otisk, aby šlo
 * doložit, co přesně uživatel odškrtl (zakladatel u #176, Z3: „Ano, verzovat“; #177).
 * Který modul to je, určuje jen {@see UsersServiceProvider}.
 */
interface RegistrationScreen extends LegalDocument
{
    /**
     * Aktuální znění rozložené na sekce obrazovky podle strojových klíčů, které definuje
     * formát modulu (zakladatel u #179: „Ano, nová verze s klíči“). Znění, které klíče nemá
     * nebo jim neodpovídá, je chyba v obsahu modulu.
     */
    public function texts(): RegistrationScreenTexts;
}
