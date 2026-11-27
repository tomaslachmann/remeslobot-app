<?php

namespace App\Domain\Calendar\Entries;

use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;

/**
 * Druh záznamu v soukromém kalendáři člena, který řemeslník zapsal větou (obsazeno #313, nepřítomnost #314):
 * jak se vypíše modelu a jak se zruší (#1478). Druhy jsou moduly v registru (tag {@see self::TAG}); zrušení a čtení se
 * podle druhu nevětví, jen projdou všechny druhy. Nový druh = nový modul a registrace v `CalendarServiceProvider`.
 */
interface CalendarEntryKind
{
    public const string TAG = 'calendar.entry_kinds';

    /** Výsledek {@see self::cancel()}: záznam se právě zrušil. */
    public const string CANCELLED = 'cancelled';

    /** Záznam už zrušený je, nic se nezměnilo. */
    public const string ALREADY_CANCELLED = 'already_cancelled';

    /** Záznam je z vnějšího kalendáře, odsud se neruší. */
    public const string EXTERNAL = 'external';

    /** Stálý kód druhu, jak ho vidí model (`busy_time`, `absence`) a jak je v události. */
    public function name(): string;

    /**
     * Záznamy člena, které do rozsahu zasahují a nejsou zrušené, s `id`; časy s posunem pásma firmy.
     *
     * `sort_unix` je začátek záznamu jako okamžik (nepřítomnost od půlnoci prvního dne v pásmu firmy), podle kterého se
     * záznamy různých druhů řadí; pro model se odstraní.
     *
     * @return list<array<string, mixed>&array{id: string, sort_unix: int}>
     */
    public function entries(string $membershipId, TimeRange $range, Timezone $timezone): array;

    /**
     * Zruší záznam `$id` člena `$membershipId`. `null`, když takový záznam tohoto druhu člen nemá (cizí nebo
     * neexistující id); jinak `outcome` je {@see self::CANCELLED}, {@see self::ALREADY_CANCELLED} nebo
     * {@see self::EXTERNAL} a `during` je čas, který záznam blokoval (okamžiky; nepřítomnost od půlnoci prvního dne
     * do půlnoci dne návratu v pásmu firmy), pro log událostí a pro kontrolu, co ten čas dál blokuje.
     *
     * @return array{outcome: string, during: TimeRange}|null
     */
    public function cancel(string $membershipId, string $id): ?array;

    /**
     * Čas, který záznam `$id` blokuje (okamžiky; nepřítomnost od půlnoci prvního dne do půlnoci dne návratu v pásmu
     * firmy, jako u {@see self::cancel()}), nebo `null`, když takový záznam tohoto druhu firma nemá (#1606).
     */
    public function during(string $id): ?TimeRange;
}
