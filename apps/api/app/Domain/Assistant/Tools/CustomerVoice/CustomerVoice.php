<?php

namespace App\Domain\Assistant\Tools\CustomerVoice;

use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Proposals\Commands\TradesmanMessage\TradesmanMessageStep;

/**
 * Jak Bára píše zákazníkovi z rozhovoru s řemeslníkem (#2064 díl 3): zpráva je vždy její, ne jeho v 1. osobě
 * (zakladatel 17. 12. 2026: „Vždy Bářina (Doporučeno)“; 21. 12. 2026 i pro zprávy o termínech: „Ano, vše Bářino
 * (Doporučeno)“). Jedno znění pro popis `write_customer` ({@see TradesmanWriting::BRIEF}) i nástrojů termínů, ať model
 * v jednom tahu nedostane dva hlasy. Jméno, kterým o řemeslníkovi mluví, má v datech rozhovoru (`speaks_for`, týž
 * zastupovaný jako v jejím představení, {@see CustomerPersonas}).
 *
 * TODO(#746): text pro model bez evalu.
 */
final class CustomerVoice
{
    /** Za koho píše a jak o řemeslníkovi mluví. */
    public const string ABOUT_HIM = 'Píšeš za sebe jako jeho asistentka, ne za něj v 1. osobě: co ti řekl o sobě („přijdu“), předej o něm jménem ze speaks_for v rozhovoru („pan Hájek přijde“); bez speaks_for o něm mluv jako o řemeslníkovi.';

    /**
     * Zpráva nástroje termínů začíná věcí: představení s pozdravem přidá kód, když ho zákazník v kanálu ještě nedostal
     * (zpráva jde jako Bářina, {@see TradesmanMessageStep}).
     */
    public const string NO_OPENING = 'Pozdrav ani představení nepiš, kód před zprávu přidá představení, když ho zákazník ještě nedostal.';
}
