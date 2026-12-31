<?php

namespace App\Domain\People\Names;

use App\Domain\Actions\Rejection;
use App\Domain\Users\Gender\AccountGender;
use App\Domain\Users\Gender\AccountGenderAsk;
use IntlChar;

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

    /** Oslovení v rozhovoru je přezdívka, ne jméno s tvary: kratší strop než u tvarů jména. */
    public const int MAX_SALUTATION_LENGTH = 40;

    /** Iniciála je jedno písmeno, v češtině i dvojznak „Ch“. */
    private const int MAX_INITIAL_LETTERS = 2;

    /** Víc se nevejde do sloupce `initial`; dva grafémy můžou mít i víc znaků. */
    private const int MAX_INITIAL_LENGTH = 16;

    public const string GENDER = 'gender';

    /** TODO(#746): nový text pro model bez evalu. */
    private const string GENDER_DESCRIPTION = 'Rod, ve kterém se o člověku česky mluví: female (napíšu jí), male (napíšu mu), unknown, když to ze jména jisté není, a vždy u firmy nebo organizace. Špatný rod je horší než žádný.';

    /** Popisy pádů říká {@see NameCase::description()}: které pády jsou, je jen tam. */
    private const array DESCRIPTIONS = [
        'short_name' => 'Krátké jméno v 1. pádě, kterým se o něm mluví. U osoby s křestním jménem a příjmením vždy jen příjmení bez titulu, '
            .'i u cizího jména (Jana Horáková → Horáková, Ing. Jana Horáková → Horáková, Horáková Jana → Horáková, Jennifer Smith → Smith). Když je známé jen '
            .'křestní jméno, to jméno (Jana → Jana). U firmy nebo organizace její jméno bez čísla domu a bez právní formy (SVJ Lipová 12 → SVJ Lipová, Stavby Novák s.r.o. → Stavby Novák).',
        'initial' => 'Iniciála do avataru: první písmeno krátkého jména, velké (Horáková → H, Šustr → Š, Chalupa → Ch, SVJ Lipová → S).',
    ];

    /**
     * @param  array{genitive: string, dative: string, accusative: string, instrumental: string}  $cases
     */
    private function __construct(
        public string $shortName,
        public string $initial,
        public array $cases,
        /** Rod, ve kterém se o člověku mluví; `null`, když ho model ze jména jistě nepozná nebo ho neřekl. */
        public ?AccountGender $gender = null,
    ) {}

    /**
     * Vlastnosti pro schéma (výstup modelu i vstup nástroje). Bez mezí délky: strict schémata
     * je neumí u všech poskytovatelů (návrh §1.7), hlídá je {@see self::fromModel()}.
     *
     * @return array<string, array{type: 'string', description: string}>
     */
    public static function schemaProperties(): array
    {
        $descriptions = self::DESCRIPTIONS;
        foreach (NameCase::cases() as $case) {
            $descriptions[$case->value] = $case->description();
        }

        return array_map(fn (string $description) => ['type' => 'string', 'description' => $description], $descriptions);
    }

    /**
     * Vlastnosti pro člověka, se kterým řemeslník jedná: tvary a k nim jeho rod (#2537). Účet má rod vlastní
     * ({@see AccountGenderAsk}), jeho tvary ho proto nenesou.
     *
     * @return array<string, array{type: 'string', description: string, enum?: list<string>}>
     */
    public static function personProperties(): array
    {
        return [...self::schemaProperties(), self::GENDER => ['type' => 'string', 'enum' => AccountGenderAsk::answers(), 'description' => self::GENDER_DESCRIPTION]];
    }

    /**
     * Odpověď modelu, nebo `null`, když nemá tvar (hodnota chybí, je moc dlouhá nebo má řídicí znak,
     * iniciála má víc než dva grafémy). Nejistý ani chybějící rod tvary neshodí. Že je iniciála písmeno, kód nepozná, to je věc modelu.
     * Volajícího nechá rozhodnout, co dál; hodnoty kromě ořezu mezer nemění.
     *
     * @param  array<array-key, mixed>  $data  výstup modelu, nebo vstup nástroje (ostatní klíče se nečtou)
     */
    public static function fromModel(array $data): ?self
    {
        $values = [];
        foreach (array_keys(self::schemaProperties()) as $key) {
            $value = is_string($data[$key] ?? null) ? trim($data[$key]) : '';
            if (! self::storable($value)) {
                return null;
            }
            $values[$key] = $value;
        }
        if (mb_strlen($values['initial']) > self::MAX_INITIAL_LENGTH || grapheme_strlen($values['initial']) > self::MAX_INITIAL_LETTERS) {
            return null;
        }

        /** @var array{genitive: string, dative: string, accusative: string, instrumental: string} $cases */
        $cases = array_intersect_key($values, array_flip(NameCase::values()));

        return new self($values['short_name'], $values['initial'], $cases, AccountGender::tryFrom(is_string($data[self::GENDER] ?? null) ? $data[self::GENDER] : ''));
    }

    /**
     * Tvary od modelu pro akci, která je ukládá s novým jménem `$displayName` (prázdné = jméno se nemění), jinak
     * odmítnutí `invalid_name_forms`. Jediné místo té kontroly pro `NamePerson` i `CreatePerson` (#1563).
     *
     * @param  array<array-key, mixed>  $forms  {@see self::toArray()}
     *
     * @throws Rejection
     */
    public static function forAction(array $forms, string $displayName): self
    {
        $parsed = self::fromModel($forms);
        if ($parsed === null || ($displayName !== '' && ! self::storable($displayName))) {
            throw new Rejection('invalid_name_forms', 'Jméno nebo jeho tvary nejsou úplné.');
        }

        return $parsed;
    }

    /** Jde oslovení v rozhovoru uložit? Prázdné je platné: znamená zpátky jméno účtu (#1651). */
    public static function salutationAllowed(string $value): bool
    {
        return $value === '' || (self::storable($value) && mb_strlen($value) <= self::MAX_SALUTATION_LENGTH);
    }

    /** Jde hodnotu od modelu uložit? Neprázdná, v mezích, bez řídicích znaků (NUL databáze odmítne). */
    public static function storable(string $value): bool
    {
        return $value !== '' && mb_strlen($value) <= self::MAX_LENGTH && self::printable($value);
    }

    /** Je text bez řídicích znaků? Délku si hlídá volající (jméno, znění šablony #56). */
    public static function printable(string $value): bool
    {
        foreach (mb_str_split($value) as $character) {
            if (IntlChar::iscntrl($character) === true) {
                return false;
            }
        }

        return true;
    }

    /**
     * Tvar pro vstup akce a zpět pro {@see self::fromModel()}; rod jen když je známý.
     *
     * @return array{short_name: string, initial: string, genitive: string, dative: string, accusative: string, instrumental: string, gender?: string}
     */
    public function toArray(): array
    {
        return ['short_name' => $this->shortName, 'initial' => $this->initial, ...$this->cases, ...($this->gender === null ? [] : [self::GENDER => $this->gender->value])];
    }
}
