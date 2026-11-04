import { fillColor, type FillColor } from './roles';

/** Bod přechodu aury: barva (může mít průhlednost `#rrggbbaa`) a místo od středu (0–1). */
export type AuraStop = { readonly color: FillColor; readonly at: number };

/**
 * Obloha jedné fáze: eliptický přechod od horního okraje dolů (CSS `radial-gradient(<x> <y>
 * at 50% 0%, …)`), který k textu vybledne do bílé.
 */
export type AuraSky = { readonly size: { readonly x: `${number}%`; readonly y: `${number}%` }; readonly stops: readonly AuraStop[] };

const fade = fillColor('#ffffff00');

/**
 * Aura za Bárou podle denní doby (návrh 8c). Barvy z karet 8c (východ, den, západ, modrá
 * hodina), ráno z obrazovky dne (prototyp „Cesta · ranní světlo“). Noc kreslí návrh jen na
 * pruhu 8c (#2f3f78 v 5:00 a 22:00, #6a6fb8 na 9 %); rozložení bodů noci je podle východu.
 */
export const auraSkies = {
  night: {
    size: { x: '150%', y: '58%' },
    stops: [
      { color: fillColor('#2f3f78'), at: 0 },
      { color: fillColor('#6a6fb8'), at: 0.3 },
      { color: fillColor('#6a6fb88c'), at: 0.55 },
      { color: fade, at: 0.78 },
    ],
  },
  sunrise: {
    size: { x: '150%', y: '58%' },
    stops: [
      { color: fillColor('#f6a9ae'), at: 0 },
      { color: fillColor('#ffc9a4'), at: 0.3 },
      { color: fillColor('#ffe4c48c'), at: 0.55 },
      { color: fade, at: 0.78 },
    ],
  },
  morning: {
    size: { x: '150%', y: '58%' },
    stops: [
      { color: fillColor('#ffd9a0'), at: 0 },
      { color: fillColor('#ffe8bd'), at: 0.35 },
      { color: fillColor('#fff3d680'), at: 0.62 },
      { color: fade, at: 0.88 },
    ],
  },
  noon: {
    size: { x: '150%', y: '55%' },
    stops: [
      { color: fillColor('#cfe4ff'), at: 0 },
      { color: fillColor('#e6f0ff'), at: 0.28 },
      { color: fillColor('#fff3d699'), at: 0.5 },
      { color: fade, at: 0.76 },
    ],
  },
  sunset: {
    size: { x: '150%', y: '58%' },
    stops: [
      { color: fillColor('#ff9a6b'), at: 0 },
      { color: fillColor('#ff8a7a'), at: 0.22 },
      { color: fillColor('#f6a3b4'), at: 0.4 },
      { color: fillColor('#ffd6c880'), at: 0.58 },
      { color: fade, at: 0.78 },
    ],
  },
  blueHour: {
    size: { x: '150%', y: '58%' },
    stops: [
      { color: fillColor('#a3b1ef'), at: 0 },
      { color: fillColor('#b4bdf3'), at: 0.24 },
      { color: fillColor('#c3c8f4'), at: 0.44 },
      { color: fillColor('#e1e4fa8c'), at: 0.6 },
      { color: fade, at: 0.8 },
    ],
  },
} as const satisfies Record<string, AuraSky>;

export type AuraSkyName = keyof typeof auraSkies;
