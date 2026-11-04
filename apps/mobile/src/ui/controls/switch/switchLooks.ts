import type { ViewStyle } from 'react-native';
import { colors, shadows, type FillColor } from '../../theme';

/** Přepínač v jednom stavu: barva dráhy, strana jezdce a stín jezdce. */
export type SwitchLook = {
  readonly track: FillColor;
  readonly thumbSide: NonNullable<ViewStyle['justifyContent']>;
  readonly thumbShadow: ViewStyle['boxShadow'];
};

/**
 * Zapnutý a vypnutý přepínač podle návrhu („Zaškrtávátko · přepínač“): zapnutý má inkoustovou
 * dráhu a jezdec vpravo, vypnutý světlou dráhu a jezdec vlevo se stínem, ať je na světlé dráze
 * vidět. Kreslí se z tokenů, takže vypadá stejně na iOS i Androidu (systémový přepínač na
 * iOS 26 má jiný tvar a dráhu si přebarví).
 */
export const switchLooks = {
  on: { track: colors.fill.ink, thumbSide: 'flex-end', thumbShadow: undefined },
  off: { track: colors.fill.track, thumbSide: 'flex-start', thumbShadow: [shadows.thumb] },
} as const satisfies Record<string, SwitchLook>;

export function switchLook(value: boolean): SwitchLook {
  return value ? switchLooks.on : switchLooks.off;
}
