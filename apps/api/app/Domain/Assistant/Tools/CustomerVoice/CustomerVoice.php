<?php

namespace App\Domain\Assistant\Tools\CustomerVoice;

use App\Domain\Assistant\Tools\WriteCustomer\Opening\OpeningCheck;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Proposals\Commands\TradesmanMessage\TradesmanMessageStep;

/**
 * Jak Bára píše zákazníkovi z rozhovoru s řemeslníkem (#2064 díl 3): zpráva je vždy její, ne jeho v 1. osobě
 * (zakladatel 17. 12. 2026: „Vždy Bářina (Doporučeno)“; 21. 12. 2026 i pro zprávy o termínech: „Ano, vše Bářino
 * (Doporučeno)“). Jedno znění v popisu pole `text` u `write_customer` i u nástrojů termínů: model ho má tam, kde zprávu
 * píše (živá zkouška live37: pravidlo daleko od pole psal v 1. osobě), a totéž řekne odmítnutí kvůli představení
 * ({@see OpeningCheck}). Jméno, kterým o řemeslníkovi mluví, má v datech rozhovoru (`speaks_for`, týž
 * zastupovaný jako v jejím představení, {@see CustomerPersonas}).
 *
 * TODO(#746): text pro model bez evalu.
 */
final class CustomerVoice
{
    /** Kdo ve zprávě mluví a jak je v ní řemeslník: fakt, proč 1. osoba neplatí, a převod na příkladu. */
    public const string ABOUT_HIM = 'Ve zprávě mluvíš ty, asistentka řemeslníka: „přijdu“ by v ní znamenalo, že přijdeš ty. O řemeslníkovi v ní piš ve 3. osobě jménem ze speaks_for, i když ti o sobě řekl „přijdu ve středu“: zákazníkovi je to „Pan Hájek přijde ve středu“. Bez speaks_for o něm mluv jako o řemeslníkovi.';

    /**
     * Zpráva nástroje termínů začíná věcí: představení s pozdravem přidá kód, když ho zákazník v kanálu ještě nedostal
     * (zpráva jde jako Bářina, {@see TradesmanMessageStep}).
     */
    public const string NO_OPENING = 'Pozdrav ani představení nepiš, kód před zprávu přidá představení, když ho zákazník ještě nedostal.';
}
