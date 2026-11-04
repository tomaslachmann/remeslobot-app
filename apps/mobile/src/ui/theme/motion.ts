/**
 * Pohyb koule Báry z prototypu návrhu (`obOrb`, hlavička dne): dýchání 4.5 s o 7 %, otáčení
 * přechodu 7 s dokola a změna velikosti podle stavu 0.6 s s mírným překmitem
 * (`cubic-bezier(.3, 1.4, .5, 1)`). Při „Omezit pohyb“ se nic z toho nehraje.
 */
export const motion = {
  orbBreathe: { duration: 4500, scale: 1.07 },
  orbSpin: { duration: 7000 },
  orbScale: { duration: 600, bezier: [0.3, 1.4, 0.5, 1] },
  /**
   * Příchod widgetu (`brPop`): 1.1 s, vyjede o 16 b zespodu ze 97 % velikosti a do 60 % času je
   * celý vidět (`cubic-bezier(.22, 1, .36, 1)`). Rozmazání z návrhu se nekreslí.
   */
  widgetArrival: { duration: 1100, bezier: [0.22, 1, 0.36, 1], rise: 16, scale: 0.97, visibleAt: 0.6 },
  /** Záře widgetu při příchodu (`brGlow`): 2.4 s, nejsilnější ve 40 % času, pak zhasne. */
  widgetGlow: { duration: 2400, peakAt: 0.4 },
} as const;
