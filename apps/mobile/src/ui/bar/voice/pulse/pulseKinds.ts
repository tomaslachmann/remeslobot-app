import type { ViewStyle } from 'react-native';
import { barSizes, colors, emberPlaces, motion } from '../../../theme';

/**
 * Druhy kruhu, který se šíří od koule při nahrávání (návrh „Hlas · nahrávání“, `brPulse`):
 * u Poslouchám okraj Žáru kousek od koule (rozšíří se za 1.6 s), u Drž a mluv výplň Žáru přes
 * celou kouli (za 1.4 s). Kruh patří kouli, barvu mu vydá místo `emberPlaces.orb`. Nový druh
 * = nový záznam.
 */
export type PulseKind = { readonly style: ViewStyle; readonly duration: number };

export const pulseKinds = {
  line: {
    style: { inset: barSizes.pulse.lineInset, borderWidth: barSizes.pulse.lineWidth, borderColor: emberPlaces.orb(colors.orb.pulseLine) },
    duration: motion.voicePulse.line,
  },
  fill: {
    style: { inset: 0, backgroundColor: emberPlaces.orb(colors.orb.pulseFill) },
    duration: motion.voicePulse.fill,
  },
} as const satisfies Record<string, PulseKind>;

export type PulseKindName = keyof typeof pulseKinds;
