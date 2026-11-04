import type { ViewStyle } from 'react-native';
import { barSizes, colors, emberPlaces } from '../../../theme';

/**
 * Druhy kruhu, který se šíří od koule při nahrávání (návrh „Hlas · nahrávání“, `brPulse`):
 * u Poslouchám okraj Žáru kousek od koule, u Drž a mluv výplň Žáru přes celou kouli.
 * Kruh patří kouli, barvu mu vydá místo `emberPlaces.orb`. Nový druh = nový záznam.
 */
export const pulseKinds = {
  line: {
    inset: barSizes.pulse.lineInset,
    borderWidth: barSizes.pulse.lineWidth,
    borderColor: emberPlaces.orb(colors.orb.pulseLine),
  },
  fill: { inset: 0, backgroundColor: emberPlaces.orb(colors.orb.pulseFill) },
} as const satisfies Record<string, ViewStyle>;

export type PulseKindName = keyof typeof pulseKinds;
