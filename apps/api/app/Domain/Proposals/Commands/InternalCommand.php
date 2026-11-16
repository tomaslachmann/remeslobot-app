<?php

namespace App\Domain\Proposals\Commands;

/**
 * Odložený příkaz, o kterém zákazník neví: nic mu neodpovídá ani neslibuje, věc zůstává uvnitř firmy
 * (přiřazení místnosti, #478). Karta s ním proto tahu se zákazníkem nevypne vynucenou odpověď (#630, #1070):
 * jinak by neznámý z toho, jestli dostal odpověď, nebo šablonu, poznal, že karta vznikla (review #1116 S2).
 * Režim se podle příkazu nevětví, zeptá se modulu.
 */
interface InternalCommand extends DeferredCommand {}
