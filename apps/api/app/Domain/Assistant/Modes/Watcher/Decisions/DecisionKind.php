<?php

namespace App\Domain\Assistant\Modes\Watcher\Decisions;

/** Jak skončil myslící tah (CONTEXT: Rozhodnutí). Stejné hodnoty hlídá CHECK `assistant_decisions_kind_check`. */
enum DecisionKind: string
{
    /** Parťák něco udělal (akce, karta); záznam přinese #1094. */
    case Acted = 'acted';
    /** Podívá se znovu později (`revisit_at`, podnět `revisit`). */
    case Revisit = 'revisit';
    /** Nic neudělá (`stay_silent`). */
    case Silent = 'silent';
}
