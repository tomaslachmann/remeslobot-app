<?php

namespace App\Domain\Company\Principal;

use App\Domain\Company\Membership;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\People\Names\NameCase;
use App\Domain\Users\Gender\AccountGender;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;

/**
 * Zastupovaný člen (CONTEXT: Zastupovaný člen, #1061): za koho parťák mluví se zákazníkem. Zakladatel
 * 14. 11. 2026 (#586): „bude mluvit za někoho jménem. Tzn všude např. dobrý den, tady asistentka pana
 * hájka, na toto se budu muset zeptat pana hájka atd….“ a ve firmě s víc lidmi „Toho, kdo má zakázku“
 * (přiřazeného k místnosti nebo zakázce; když nikdo, vlastníka firmy).
 *
 * Texty pro zákazníka o něm mluví „pan Hájek“, „pana Hájka“, „panu Hájkovi“: oslovení vybere rod účtu
 * z hotových slov, tvar jména v každém pádě je od modelu nebo z Nastavení (#1060), kód nic neskloňuje
 * (ADR 0041). Kdo to je, říká jen {@see self::of()}; šablony, fráze a oznámení AI ho dostanou s personou
 * ({@see AssistantPersona::principal()}, {@see CustomerPersonas}).
 */
final readonly class Principal
{
    /** Oslovení muže v pádech `name_forms`; žena je „paní“ ve všech pádech. */
    private const array MALE_TITLES = ['genitive' => 'pana', 'dative' => 'panu', 'accusative' => 'pana', 'instrumental' => 'panem'];

    /** Zástupné slovo v pádech, dokud zastupovaného neznáme (dosavadní texty). */
    private const array PLACEHOLDER_CASES = ['genitive' => 'řemeslníka', 'dative' => 'řemeslníkovi', 'accusative' => 'řemeslníka', 'instrumental' => 'řemeslníkem'];

    /**
     * @param  array<string, string>  $cases  pády s oslovením pod klíči {@see NameCase}
     */
    private function __construct(
        /** 1. pád s oslovením: „pan Hájek“, „paní Hájková“. */
        public string $nominative,
        private array $cases,
        private AccountGender $gender,
        private bool $named,
    ) {}

    /**
     * Uživatel zastupovaného člena firmy `$companyId`: člen `$actingUserId`, za kterého parťák jedná, jinak
     * nejstarší vlastník ({@see Membership::eldestOwner()}); `null`, když za nikoho nejedná a firma aktivního
     * vlastníka nemá. Jediné místo pravidla „Toho, kdo má zakázku“ (#1061, #1171): jméno pro zákazníka
     * ({@see self::of()}), kalendář Hlídače, krok v Rozhovoru, pracovní doba ve složce. Čte ve firmě z
     * `CompanyContext::run()` volajícího (pod RLS jiné firmy vlastníka nenajde).
     *
     * TODO(#596): člen přiřazený k místnosti nebo zakázce (člen termínu nebo zakázky), až přiřazení bude; přibude
     * parametr subjektu a volající ho předají. Když nikdo, dál vlastník.
     */
    public static function memberId(string $companyId, ?string $actingUserId = null): ?string
    {
        return $actingUserId ?? Membership::eldestOwner($companyId);
    }

    /**
     * Za koho parťák mluví se zákazníky firmy `$companyId`: zastupovaný člen ({@see self::memberId()}).
     * `null`, když firma vlastníka nemá, nebo jeho účet ještě nemá rod či tvary jména (job je nedoplnil, model
     * selhal, účet se přejmenoval, stávající člen je nedostal). Tvar se pak nevymýšlí: texty mluví jako dosud
     * ({@see self::placeholder()}).
     *
     * TODO(#1062): rod je v registraci zatím nepovinný, účet bez rodu dá `null`.
     */
    public static function of(string $companyId): ?self
    {
        return CompanyContext::run($companyId, function () use ($companyId): ?self {
            $owner = self::memberId($companyId);
            $user = $owner === null ? null : User::query()->whereKey($owner)->first(['id', 'gender', 'short_name', 'name_forms']);
            $gender = $user?->gender;
            $shortName = $user?->short_name;
            $forms = $user?->name_forms;
            if ($gender === null || $shortName === null || $forms === null) {
                return null;
            }
            $cases = [];
            foreach (NameCase::values() as $case) {
                $cases[$case] = $gender->pick('paní', self::MALE_TITLES[$case])." {$forms[$case]}";
            }

            return new self($gender->pick('paní', 'pan')." {$shortName}", $cases, $gender, true);
        });
    }

    /**
     * Zástupné slovo, dokud zastupovaného neznáme: dosavadní texty („řemeslník“). Slovo je mužského
     * rodu („řemeslník sám, napíšu mu to“).
     */
    public static function placeholder(): self
    {
        return new self('řemeslník', self::PLACEHOLDER_CASES, AccountGender::Male, false);
    }

    /** Jméno s oslovením v pádě `$case` („pana Hájka“, „panu Hájkovi“). */
    public function in(NameCase $case): string
    {
        return $this->cases[$case->value];
    }

    /** Tvar textu podle rodu zastupovaného („sám“, „sama“). */
    public function pick(string $female, string $male): string
    {
        return $this->gender->pick($female, $male);
    }

    /**
     * Jméno ve všech pádech jako data pro model (téma scénáře, podklad kontroly); `null` u zástupného
     * slova, jméno model nedostane.
     *
     * @return array<string, string>|null
     */
    public function data(): ?array
    {
        return $this->named ? ['name' => $this->nominative, ...$this->cases] : null;
    }
}
