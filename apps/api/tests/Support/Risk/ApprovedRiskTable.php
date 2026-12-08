<?php

namespace Tests\Support\Risk;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\Verdict;

/**
 * Schválená tabulka brány (#212): třída rizika × aktér × povolení oblasti. Zakladatel 3. 11. 2026:
 * „náš produkt je autonomie, nesmíme asistentovi uříznout ruce, spíš jen se zeptat vždy dokud
 * nemá důvěru a nastavený dobrý a pevný ruleset“. Je zapsaná nezávisle na modulech tříd, aby
 * testy měly s čím porovnat.
 */
final class ApprovedRiskTable
{
    public const string COMPANY = '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0d';

    public const string USER = '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0e';

    /**
     * Aktéři tabulky: kdo akci chce provést.
     *
     * @return array<string, Actor>
     */
    public static function actors(): array
    {
        return [
            'řemeslník' => Actor::tradesman(self::COMPANY, self::USER),
            'systém' => Actor::system(self::COMPANY),
            'parťák za uživatele' => Actor::assistantFor(self::COMPANY, self::USER),
            'parťák v rozhovoru se zákazníkem' => Actor::assistant(self::COMPANY),
            'zákazník přes odkaz' => Actor::customerLink(self::COMPANY, self::USER),
        ];
    }

    /**
     * Třída → aktér → [bez povolení oblasti, s povolením oblasti].
     *
     * @return array<string, array<string, array{Verdict, Verdict}>>
     */
    public static function rows(): array
    {
        $everyone = fn (Verdict $verdict) => array_fill_keys(array_keys(self::actors()), [$verdict, $verdict]);
        $untilGranted = [Verdict::Propose, Verdict::ExecuteAndNotify];

        return [
            // Volná: čtení, poznámka.
            'free' => $everyone(Verdict::Execute),
            // Kontakty a zakázky: za uživatele rovnou („Ano, rovnou“), jinak jako na povolení.
            'free_for_user' => [
                ...$everyone(Verdict::Execute),
                'parťák v rozhovoru se zákazníkem' => $untilGranted,
            ],
            // Peníze, závazek, nastavení firmy: bez povolení návrh, s povolením provede a řemeslník dostane zprávu.
            'confirm_until_granted' => [
                ...$everyone(Verdict::Execute),
                'parťák za uživatele' => $untilGranted,
                'parťák v rozhovoru se zákazníkem' => $untilGranted,
            ],
            // Podržení termínu (rozhodnutí manažera G1 k #345): v rozhovoru se zákazníkem bez povolení rovnou
            // jako žádost, která čeká na řemeslníka (žádný návrh „smím podržet?“), s povolením rovnou
            // domluvený a řemeslník dostane zprávu. Za uživatele jako závazek.
            'request_until_granted' => [
                ...$everyone(Verdict::Execute),
                'parťák za uživatele' => $untilGranted,
                'parťák v rozhovoru se zákazníkem' => [Verdict::Execute, Verdict::ExecuteAndNotify],
            ],
            // Sleva, vlastní pravidla, samostatnost, přístupy: vždy návrh; zákazník nikdy.
            'always_confirm' => [
                ...$everyone(Verdict::Execute),
                'parťák za uživatele' => [Verdict::Propose, Verdict::Propose],
                'parťák v rozhovoru se zákazníkem' => [Verdict::Reject, Verdict::Reject],
                'zákazník přes odkaz' => [Verdict::Reject, Verdict::Reject],
            ],
            // Oprava zprávy a sleva ze slov řemeslníka (#1612): parťák vždy návrh, i s povolením a i v tahu za zákazníka
            // (karta pro řemeslníka, ne odmítnutí); ostatní aktéři jako u `confirm_until_granted`.
            'always_propose' => [
                ...$everyone(Verdict::Execute),
                'parťák za uživatele' => [Verdict::Propose, Verdict::Propose],
                'parťák v rozhovoru se zákazníkem' => [Verdict::Propose, Verdict::Propose],
            ],
            // Pravidla, ceník, cizí data: zákazník přes odkaz ani přes injekci v textu nikdy.
            'customer_never' => [
                ...$everyone(Verdict::Execute),
                'parťák v rozhovoru se zákazníkem' => [Verdict::Reject, Verdict::Reject],
                'zákazník přes odkaz' => [Verdict::Reject, Verdict::Reject],
            ],
        ];
    }

    /**
     * Nejpřísnější verdikt tříd `$classes` pro aktéra `$label` (pořadí přísnosti zapsané tady,
     * nezávisle na výčtu).
     *
     * @param  list<string>  $classes
     */
    public static function expected(array $classes, string $label, bool $granted): Verdict
    {
        $order = [Verdict::Execute, Verdict::ExecuteAndNotify, Verdict::Propose, Verdict::Reject];
        $verdicts = array_map(fn (string $class) => self::rows()[$class][$label][(int) $granted], $classes);

        return $order[max(array_map(fn (Verdict $verdict) => array_search($verdict, $order, true), $verdicts))];
    }
}
