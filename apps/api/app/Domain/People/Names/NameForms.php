<?php

namespace App\Domain\People\Names;

/**
 * Jak se o někom mluví, jako data od modelu (ADR 0041, rozhodnutí zakladatele k #458 a #457):
 * krátké jméno, iniciála a pády krátkého jména, které texty potřebují. Kód je jen přenáší
 * a hlídá tvar odpovědi, nic z nich neskládá ani neodvozuje. Stejný tvar a popisy polí dostane
 * model ve výstupním schématu i v nástroji, aby oba vyplnil podle stejných pravidel.
 */
final readonly class NameForms
{
    /** Víc se do textů nevejde; delší hodnota je chyba modelu, ne jméno. */
    public const int MAX_LENGTH = 120;

    /** Iniciála je jedno písmeno, v češtině i dvojznak „Ch“. */
    private const int MAX_INITIAL_LETTERS = 2;

    private const array DESCRIPTIONS = [
        'short_name' => 'Krátké jméno v 1. pádě, kterým se o něm mluví. U osoby s křestním jménem a příjmením vždy jen příjmení bez titulu, '
            .'i u cizího jména (Jana Horáková → Horáková, Ing. Jana Horáková → Horáková, Horáková Jana → Horáková, Jennifer Smith → Smith). Když je známé jen '
            .'křestní jméno, to jméno (Jana → Jana). U firmy nebo organizace její jméno bez čísla domu a bez právní formy (SVJ Lipová 12 → SVJ Lipová, Stavby Novák s.r.o. → Stavby Novák).',
        'initial' => 'Iniciála do avataru: první písmeno krátkého jména, velké (Horáková → H, Šustr → Š, Chalupa → Ch, SVJ Lipová → S).',
        'genitive' => 'Krátké jméno ve 2. pádě, samotné bez předložky: Horákové, Malého, Nováka, Smitha, Jany. Co se česky neskloňuje (Jennifer Smith, SVJ Lipová), zůstane beze změny.',
        'dative' => 'Krátké jméno ve 3. pádě, samotné bez předložky: Horákové, Malému, Novákovi, Janě. Co se česky neskloňuje, zůstane beze změny.',
        'accusative' => 'Krátké jméno ve 4. pádě, samotné bez předložky: Horákovou, Malého, Nováka, Janu. Co se česky neskloňuje, zůstane beze změny.',
        'instrumental' => 'Krátké jméno v 7. pádě, samotné bez předložky: Horákovou, Malým, Novákem, Janou. Co se česky neskloňuje, zůstane beze změny.',
    ];

    /**
     * @param  array{genitive: string, dative: string, accusative: string, instrumental: string}  $cases
     */
    private function __construct(
        public string $shortName,
        public string $initial,
        public array $cases,
    ) {}

    /**
     * Vlastnosti pro schéma (výstup modelu i vstup nástroje). Bez mezí délky: strict schémata
     * je neumí u všech poskytovatelů (návrh §1.7), hlídá je {@see self::fromModel()}.
     *
     * @return array<string, array{type: 'string', description: string}>
     */
    public static function schemaProperties(): array
    {
        return array_map(fn (string $description) => ['type' => 'string', 'description' => $description], self::DESCRIPTIONS);
    }

    /**
     * Odpověď modelu, nebo `null`, když nemá tvar (chybí hodnota, je moc dlouhá, iniciála není
     * písmeno). Volajícího nechá rozhodnout, co dál; hodnoty kromě ořezu mezer nemění.
     *
     * @param  array<array-key, mixed>  $data  výstup modelu, nebo vstup nástroje (ostatní klíče se nečtou)
     */
    public static function fromModel(array $data): ?self
    {
        $values = [];
        foreach (array_keys(self::DESCRIPTIONS) as $key) {
            $value = is_string($data[$key] ?? null) ? trim($data[$key]) : '';
            if ($value === '' || mb_strlen($value) > self::MAX_LENGTH) {
                return null;
            }
            $values[$key] = $value;
        }
        if (grapheme_strlen($values['initial']) > self::MAX_INITIAL_LETTERS) {
            return null;
        }

        return new self($values['short_name'], $values['initial'], [
            'genitive' => $values['genitive'],
            'dative' => $values['dative'],
            'accusative' => $values['accusative'],
            'instrumental' => $values['instrumental'],
        ]);
    }

    /**
     * Tvar pro vstup akce a zpět pro {@see self::fromModel()}.
     *
     * @return array{short_name: string, initial: string, genitive: string, dative: string, accusative: string, instrumental: string}
     */
    public function toArray(): array
    {
        return ['short_name' => $this->shortName, 'initial' => $this->initial, ...$this->cases];
    }
}
