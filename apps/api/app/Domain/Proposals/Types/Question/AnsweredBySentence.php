<?php

namespace App\Domain\Proposals\Types\Question;

/**
 * Obsah otázky, na kterou smí Bára za řemeslníka odpovědět podle jeho věty v rozhovoru tak, jak by odpověděl na kartě:
 * vybranou možností, nebo jeho vlastními slovy (#1604, story #1597 UC-5: „potvrď mu to“, „dej mu radši čtvrtek“).
 * Odpověď jde touž cestou jako ťuknutí, jen aktérem je Bára za uživatele. Kdo značku nemá, zůstává na tlačítkách
 * (fail-closed; zakladatel 8. 11. 2026 k #616: „Jen předání (Recommended)“, termíny přidala story #1597, N-US4).
 * Které možnosti obsah nabízí, říká jeho `options()`; podpis zařízení obsah se značkou nevyžaduje.
 */
interface AnsweredBySentence {}
