/**
 * Pohyb koule Báry z prototypu návrhu (`obOrb`, hlavička dne): dýchání 4.5 s o 7 %, otáčení
 * přechodu 7 s dokola a změna velikosti podle stavu 0.6 s s mírným překmitem
 * (`cubic-bezier(.3, 1.4, .5, 1)`). Při „Omezit pohyb“ se nic z toho nehraje.
 */
export const motion = {
  orbBreathe: { duration: 4500, scale: 1.07 },
  orbSpin: { duration: 7000 },
  orbScale: { duration: 600, bezier: [0.3, 1.4, 0.5, 1] },
} as const;
