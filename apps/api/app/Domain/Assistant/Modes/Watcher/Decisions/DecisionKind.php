<?php

namespace App\Domain\Assistant\Modes\Watcher\Decisions;

/** Jak skončil myslící tah (CONTEXT: Rozhodnutí). Stejné hodnoty hlídá CHECK `assistant_decisions_kind_check`. */
enum DecisionKind: string
{
    /**
     * Parťák jednal (návrh řemeslníkovi, stažení vlastní karty #1171) a nerozhodl nástrojem rozhodnutí; zapíše ho konec
     * tahu (#1094). Nese první kartu, kterou tah založil nebo vzal zpátky, ne nutně založenou.
     */
    case Acted = 'acted';
    /** Podívá se znovu později (`revisit_at`, podnět `revisit`). */
    case Revisit = 'revisit';
    /** Nic neudělá (`stay_silent`). */
    case Silent = 'silent';
}
