import type { Signature } from './strokes';

/** Ukázkový podpis pro příběhy: vlnovka a tečka na ploše 320 × 180. */
export const sampleSignature: Signature = {
  width: 320,
  height: 180,
  strokes: [
    [
      { x: 40, y: 110 },
      { x: 70, y: 60 },
      { x: 95, y: 120 },
      { x: 125, y: 70 },
      { x: 150, y: 115 },
      { x: 190, y: 80 },
      { x: 230, y: 105 },
      { x: 280, y: 95 },
    ],
    [{ x: 205, y: 55 }],
  ],
};
