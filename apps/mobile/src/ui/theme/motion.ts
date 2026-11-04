/**
 * Pohyb z návrhu. Koule Báry z prototypu (`obOrb`, hlavička dne): dýchání 4.5 s o 7 %,
 * otáčení přechodu 7 s dokola a změna velikosti podle stavu 0.6 s s mírným překmitem
 * (`cubic-bezier(.3, 1.4, .5, 1)`). Při „Omezit pohyb“ se nic z toho nehraje.
 */
export const motion = {
  orbBreathe: { duration: 4500, scale: 1.07 },
  orbSpin: { duration: 7000 },
  orbScale: { duration: 600, bezier: [0.3, 1.4, 0.5, 1] },
  /** Rámeček lišty při nahrávání obíhá za 3 s (návrh „Hlas · nahrávání“, `brSpin`). */
  voiceSpin: { duration: 3000 },
  /** Kruh kolem koule při nahrávání se za 1.6 s rozšíří na 1.7× a zmizí (`brPulse`). */
  voicePulse: { duration: 1600, scale: 1.7 },
  /** Spodní list vyjede za 0.55 s (`drUp`) a rozhovor pod ním ztmavne za 0.35 s (`drFade`). */
  sheetRise: { duration: 550, bezier: [0.22, 1, 0.36, 1] },
  scrimFade: { duration: 350 },
} as const;
