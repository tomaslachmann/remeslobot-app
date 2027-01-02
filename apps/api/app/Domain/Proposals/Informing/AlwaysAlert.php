<?php

namespace App\Domain\Proposals\Informing;

/**
 * Proč se řemeslník o výstupu dozví nahlas, ať dohoda o komunikaci říká cokoli (ADR 0051, „Kdy Bára vyruší i přes neruš“).
 * Důvod dává jen kód, který výstup zakládá; model ho nikdy neurčuje (zakladatel 31. 12. 2026: „Výjimky z ticha musí určovat
 * doménový kód.“). Hodnoty jsou ve vstupu `RaiseProposal` v záznamu akcí, enum bez hodnoty by se neuložil.
 */
enum AlwaysAlert: string
{
    case AccountSecurity = 'account_security';
    /** Bára úkol převzala a nedokončí ho: pokusy, které smí zopakovat sama, došly, nebo další nepomůže. Dočasná chyba sem nepatří. */
    case UnfinishedTask = 'unfinished_task';
    /** Zákazník čeká a lhůta vyprší dřív, než by se to řemeslník jinak dozvěděl. */
    case CustomerWaiting = 'customer_waiting';
    /** Řemeslník si o to řekl sám. */
    case AskedFor = 'asked_for';
    /** Karta nebo otázka čeká na jeho odpověď ({@see About::card()}). */
    case Card = 'card';
}
