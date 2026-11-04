import { toHex, type Oklch } from './oklch';
import { fillColor, textColor, type FillColor, type TextColor } from './roles';

/** Podklad a text na něm v OKLCH, jak je kreslí návrh (stavy, lidé). */
export type TonePair = { readonly background: Oklch; readonly foreground: Oklch };

/** Podklad a text na něm, připravené pro React Native. */
export type ColorPair = { readonly background: FillColor; readonly foreground: TextColor };

export function toColorPair(tone: TonePair): ColorPair {
  return { background: fillColor(toHex(tone.background)), foreground: textColor(toHex(tone.foreground)) };
}
