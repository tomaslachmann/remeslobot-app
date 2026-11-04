import { listeningColors } from './bara';
import { emberPlaces } from './ember';

/**
 * Barvy koule pro lištu, když Bára poslouchá (#426), už vydané místem `emberPlaces.listening`:
 * sloupky vlnky, body prosvícení spodku pro `backgroundImage` a stín pod rámečkem
 * (`0 10px 30px`). Stín je barva s odsazením, proto bydlí u barev jako `shadows`.
 */
export const listeningPaint = {
  wave: listeningColors.wave.map(emberPlaces.listening),
  glowStops: listeningColors.glow.map(({ color, at }) => ({ color: emberPlaces.listening(color), positions: [`${at * 100}%`] })),
  frameShadow: { offsetX: 0, offsetY: 10, blurRadius: 30, color: emberPlaces.listening(listeningColors.frameShadow) },
} as const;
