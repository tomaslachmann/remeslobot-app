import { fillColor, type FillColor } from './roles';

/** Bod přechodu aury: barva (může mít průhlednost `#rrggbbaa`) a místo od horního okraje (0–1). */
export type AuraStop = { readonly color: FillColor; readonly at: number };

/** Obloha jedné fáze dne: body přechodu od horního okraje obrazovky dolů. */
export type AuraSky = { readonly stops: readonly AuraStop[] };

/**
 * Tvar aury na obrazovce (prototyp obrazovky dne v návrhu): elipsa 150 % šířky a 36 % výšky
 * se středem nahoře, takže barva je vidět jen v horní třetině a k textu vybledne (8c).
 */
export const auraShape = { x: '150%', y: '36%' } as const;

const fade = fillColor('#ffffff00');

/**
 * Oblohy fází dne (návrh 8c). Východ, ráno, den a modrá hodina jsou z obrazovky dne
 * v prototypu („Ráno · východ slunce“, „Cesta · ranní světlo“, „Odpoledne · den“, „Večer ·
 * modrá hodina“). Západ prototyp na obrazovce nemá, je z karty 8c.
 */
export const auraSkies = {
  // TODO(#441): světlejší noc dokreslí návrh. Dnes jen barvy pruhu 8c (#2f3f78, #6a6fb8),
  // na kterých inkoust nemá kontrast 4.5 : 1.
  night: {
    stops: [
      { color: fillColor('#2f3f78'), at: 0 },
      { color: fillColor('#6a6fb8'), at: 0.35 },
      { color: fillColor('#6a6fb880'), at: 0.62 },
      { color: fade, at: 0.88 },
    ],
  },
  sunrise: {
    stops: [
      { color: fillColor('#f6a9ae'), at: 0 },
      { color: fillColor('#ffc9a4'), at: 0.35 },
      { color: fillColor('#ffe4c480'), at: 0.62 },
      { color: fade, at: 0.88 },
    ],
  },
  morning: {
    stops: [
      { color: fillColor('#ffd9a0'), at: 0 },
      { color: fillColor('#ffe8bd'), at: 0.35 },
      { color: fillColor('#fff3d680'), at: 0.62 },
      { color: fade, at: 0.88 },
    ],
  },
  noon: {
    stops: [
      { color: fillColor('#cfe4ff'), at: 0 },
      { color: fillColor('#e6f0ff'), at: 0.32 },
      { color: fillColor('#fff3d680'), at: 0.6 },
      { color: fade, at: 0.86 },
    ],
  },
  sunset: {
    stops: [
      { color: fillColor('#ff9a6b'), at: 0 },
      { color: fillColor('#ff8a7a'), at: 0.22 },
      { color: fillColor('#f6a3b4'), at: 0.4 },
      { color: fillColor('#ffd6c880'), at: 0.58 },
      { color: fade, at: 0.78 },
    ],
  },
  blueHour: {
    stops: [
      { color: fillColor('#a3b1ef'), at: 0 },
      { color: fillColor('#b8c1f3'), at: 0.3 },
      { color: fillColor('#d6dbf88c'), at: 0.58 },
      { color: fade, at: 0.86 },
    ],
  },
} as const satisfies Record<string, AuraSky>;

export type AuraSkyName = keyof typeof auraSkies;
