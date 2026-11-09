/**
 * Pohyb z návrhu. Koule Báry dýchá o 7 % a mění velikost podle stavu za 0.6 s s mírným
 * překmitem (`cubic-bezier(.3, 1.4, .5, 1)`). Tempo dýchání a otáčení přechodu patří stavu
 * koule (`orbTempo`). Při „Omezit pohyb“ se nic z toho nehraje.
 */
export const motion = {
  orbBreathe: { scale: 1.07 },
  /**
   * Tempo koule v ms: jeden nádech a výdech a jedna otočka přechodu.
   * - `calm`: koule z prototypu (`obOrb`, hlavička dne), 4.5 s a 7 s;
   * - `hearing`: 1 Poslouchám („Hlas · nahrávání“), `brBreathe 2.2s` a `brSpin 3s`;
   * - `holding`: 3 Drž a mluv, `brBreathe 2.2s` a `brSpin 2.5s`.
   */
  orbTempo: {
    calm: { breathe: 4500, spin: 7000 },
    hearing: { breathe: 2200, spin: 3000 },
    holding: { breathe: 2200, spin: 2500 },
    /**
     * Bára přemýšlí (35, `bwBreath 2.6s`): dýchá 0,92–1,08, koule se otáčí jako v klidu. Začne
     * 0,5 s po objevení: objeví se 0,4 s po větě, dýchá od 0,9 s jako krátká otázka v 35d.
     */
    thinking: { breathe: 2600, spin: 7000, breathScale: [0.92, 1.08], startAfter: 500 },
  },
  orbScale: { duration: 600, bezier: [0.3, 1.4, 0.5, 1] },
  /** Rámeček lišty při nahrávání obíhá za 3 s (návrh „Hlas · nahrávání“, `brSpin`). */
  voiceSpin: { duration: 3000 },
  /**
   * Kruh kolem koule při nahrávání se rozšíří na 1.7× a zmizí (`brPulse`): u Poslouchám za
   * 1.6 s, u Drž a mluv za 1.4 s.
   */
  voicePulse: { scale: 1.7, line: 1600, fill: 1400 },
  /**
   * Sloupky vlnky kmitají každý sám (`brWave`, scaleY 0.35 ↔ 1): periody po řadě 0.7 / 0.9 /
   * 1.1 / 0.8 / 1.0 s dokola, každý další sloupek začne o 0.07 s později.
   */
  voiceWave: { periods: [700, 900, 1100, 800, 1000], delayStep: 70 },
  /**
   * Křivka příchodu `cubic-bezier(.22, 1, .36, 1)`: rychle vyjede a měkce dosedne. Stejná pro
   * spodní list (`drUp`) i widget (`brPop`).
   */
  arrivalCurve: [0.22, 1, 0.36, 1],
  /**
   * Věta Báry po slovech (`sentence`, `wordDelays` a `brWord` z návrhu, onboarding v sekci 13).
   * Slovo vyjede za 0.9 s o 0.12 em zespodu (`arrivalCurve`), první za 350 ms, další po 170 ms,
   * po čárce o 220 ms a po tečce o 480 ms déle. Věta doběhne 250 ms po poslední pauze. Rozmazání
   * z návrhu se nekreslí: v návrhu po dosednutí text vibruje a to být nemá.
   */
  sentenceWord: { duration: 900, riseEm: 0.12, firstAfter: 350, step: 170, afterClause: 220, afterSentence: 480, tail: 250 },
  /**
   * Bára přemýšlí (návrh 35, #705). Pod `appearAfter` se nic neukáže, řádek pak vyjede za `fadeIn`
   * (`brIn`), první slovo za `firstWordAfter`. Slovo se objeví po `word.step`, za čárkou o 450 ms
   * a za tečkou o 900 ms později, a vyjede za `wordFade` (`brIn .9s`). Nová myšlenka vymění řádek
   * za `lineSwap` (`brRise`), `lineMinWords` slov nejméně. Po posledním slově počká `settle`, pak se
   * sbalí do řádku, který vyjede za `traceFadeIn`.
   */
  thinking: {
    appearAfter: 400,
    fadeIn: 600,
    firstWordAfter: 500,
    word: { step: 250, afterClause: 450, afterSentence: 900 },
    wordFade: 900,
    lineSwap: 1100,
    lineMinWords: 3,
    settle: 1500,
    traceFadeIn: 500,
  },
  /**
   * Halo kolem přemýšlející koule (`bwHalo`): 2.6 s, z 1× na 2.1×, průhlednost 0.55 → 0, druhá vlna
   * o 1.3 s později. Nejdřív neviditelné: v klidu před startem vlny nemá být vidět nic (`visibleFrom`).
   */
  thinkingHalo: { duration: 2600, scale: 2.1, opacity: 0.55, stagger: 1300, curve: [0.2, 0.6, 0.3, 1], visibleFrom: 0.001 },
  /** Spodní list vyjede za 0.55 s (`drUp`, `arrivalCurve`) a rozhovor pod ním ztmavne za 0.35 s (`drFade`). */
  sheetRise: { duration: 550 },
  scrimFade: { duration: 350 },
  /**
   * Příchod widgetu (`brPop`): 1.1 s, vyjede o 16 b zespodu ze 97 % velikosti a do 60 % času je
   * celý vidět (`arrivalCurve`). Rozmazání z návrhu se nekreslí.
   */
  widgetArrival: { duration: 1100, rise: 16, scale: 0.97, visibleAt: 0.6 },
  /** Záře widgetu při příchodu (`brGlow`): 2.4 s, nejsilnější ve 40 % času, pak zhasne. */
  widgetGlow: { duration: 2400, peakAt: 0.4 },
} as const;
