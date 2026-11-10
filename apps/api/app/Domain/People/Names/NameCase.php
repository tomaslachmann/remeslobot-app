<?php

namespace App\Domain\People\Names;

/**
 * Pád, ve kterém má člověk hotový tvar krátkého jména (`persons.name_forms`): jediný seznam
 * pádů. Berou si ho z něj tvary od modelu ({@see NameForms}), kontrakt API i dosazení do věty
 * Báry, takže nový nebo přejmenovaný pád se nikde nerozejde. První pád je krátké jméno samo.
 * Který pád do věty patří, říká model hodnotou, kód ho z věty nehádá (ADR 0041).
 */
enum NameCase: string
{
    case Genitive = 'genitive';
    case Dative = 'dative';
    case Accusative = 'accusative';
    case Instrumental = 'instrumental';

    /** Co má model do pole pádu napsat (výstupní schéma i nástroj, {@see NameForms::schemaProperties()}). */
    public function description(): string
    {
        return match ($this) {
            self::Genitive => 'Krátké jméno ve 2. pádě, samotné bez předložky: Horákové, Malého, Nováka, Smitha, Jany. Co se česky neskloňuje (Jennifer Smith, SVJ Lipová), zůstane beze změny.',
            self::Dative => 'Krátké jméno ve 3. pádě, samotné bez předložky: Horákové, Malému, Novákovi, Janě. Co se česky neskloňuje, zůstane beze změny.',
            self::Accusative => 'Krátké jméno ve 4. pádě, samotné bez předložky: Horákovou, Malého, Nováka, Janu. Co se česky neskloňuje, zůstane beze změny.',
            self::Instrumental => 'Krátké jméno v 7. pádě, samotné bez předložky: Horákovou, Malým, Novákem, Janou. Co se česky neskloňuje, zůstane beze změny.',
        };
    }

    /**
     * Hodnoty všech pádů, klíče `name_forms`.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
