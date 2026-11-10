<?php

namespace App\Domain\People\Names;

/**
 * Pád, ve kterém má člověk hotový tvar krátkého jména ({@see NameForms}, `persons.name_forms`).
 * První pád je krátké jméno samo. Který pád do věty patří, říká model hodnotou, kód ho z věty
 * nehádá (ADR 0041).
 */
enum NameCase: string
{
    case Genitive = 'genitive';
    case Dative = 'dative';
    case Accusative = 'accusative';
    case Instrumental = 'instrumental';
}
