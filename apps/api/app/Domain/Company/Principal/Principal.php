<?php

namespace App\Domain\Company\Principal;

use App\Domain\Company\Membership;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Users\Gender\AccountGender;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;

/**
 * Zastupovaný člen (CONTEXT: Zastupovaný člen, #1061): za koho parťák mluví se zákazníkem. Zakladatel
 * 14. 11. 2026 (#586): „bude mluvit za někoho jménem. Tzn všude např. dobrý den, tady asistentka pana
 * hájka, na toto se budu muset zeptat pana hájka atd….“ a ve firmě s víc lidmi „Toho, kdo má zakázku“
 * (přiřazeného k místnosti nebo zakázce; když nikdo, vlastníka firmy).
 *
 * Texty pro zákazníka o něm mluví „pan Hájek“, „pana Hájka“: oslovení vybere rod účtu, tvar jména je
 * od modelu nebo z Nastavení (#1060), kód nic neskloňuje (ADR 0041). Kdo to je, říká jen
 * {@see self::of()}; šablony a oznámení AI ho dostanou s personou ({@see AssistantPersona::principal()}).
 */
final readonly class Principal
{
    private function __construct(
        /** 1. pád s oslovením: „pan Hájek“, „paní Hájková“. */
        public string $nominative,
        /** 2. pád s oslovením: „pana Hájka“, „paní Hájkové“. */
        public string $genitive,
        private AccountGender $gender,
    ) {}

    /**
     * Za koho parťák mluví se zákazníky firmy `$companyId`: vlastník firmy ({@see Membership::eldestOwner()}).
     * `null`, když firma vlastníka nemá, nebo jeho účet ještě nemá rod či tvary jména (job je nedoplnil, model
     * selhal, účet se přejmenoval, stávající člen je nedostal). Tvar se pak nevymýšlí: texty mluví jako dosud
     * ({@see self::placeholder()}).
     *
     * TODO(#596): člen přiřazený k místnosti nebo zakázce, až přiřazení bude; přibude parametr místnosti
     * a volající (hranice odchozích zpráv, převzetí zprávy, scénář) ho předají.
     * TODO(#1062): rod je v registraci zatím nepovinný, účet bez rodu dá `null`.
     */
    public static function of(string $companyId): ?self
    {
        return CompanyContext::run($companyId, function () use ($companyId): ?self {
            $owner = Membership::eldestOwner($companyId);
            $user = $owner === null ? null : User::query()->whereKey($owner)->first(['id', 'gender', 'short_name', 'name_forms']);
            $gender = $user?->gender;
            $shortName = $user?->short_name;
            $genitive = $user?->name_forms['genitive'] ?? null;
            if ($gender === null || $shortName === null || $genitive === null) {
                return null;
            }

            return new self($gender->pick("paní {$shortName}", "pan {$shortName}"), $gender->pick("paní {$genitive}", "pana {$genitive}"), $gender);
        });
    }

    /**
     * Zástupné slovo, dokud zastupovaného neznáme: dosavadní texty („řemeslník“). Slovo je mužského
     * rodu („řemeslník sám, napíšu mu to“).
     */
    public static function placeholder(): self
    {
        return new self('řemeslník', 'řemeslníka', AccountGender::Male);
    }

    /** Tvar textu podle rodu zastupovaného („sám“, „sama“). */
    public function pick(string $female, string $male): string
    {
        return $this->gender->pick($female, $male);
    }
}
