import type { ViewStyle } from 'react-native';
import { shadows } from '../../theme';

/**
 * Registr prstenců avataru: bez prstence, nebo papírový prstenec 2 kolem kolečka, který ho
 * oddělí od podkladu v barvě člověka (hlavička místnosti, 17a). Prstenec kreslí stín bez
 * rozostření, takže kolečko nezvětší a rozložení se nehne. Nový prstenec = nový záznam.
 */
export const avatarRings = {
  none: [],
  paper: [shadows.paperRing],
} as const satisfies Record<string, ViewStyle['boxShadow']>;

export type AvatarRingName = keyof typeof avatarRings;
