import type { TextStyle } from 'react-native';
import type { IdentitySize } from '../identitySize';

/**
 * Písmo iniciál podle velikosti avataru. Návrh kreslí 48 → 17, 40 → 15 a 72 → 28 extra
 * tučně; 96 → 37 je přepočtené podle 72 (rozhodnutí zakladatele k #424).
 */
export const avatarInitials = {
  large: { fontSize: 37, fontWeight: '800' },
  medium: { fontSize: 17, fontWeight: '700' },
  small: { fontSize: 15, fontWeight: '700' },
  // TODO(#441): avatar 18 dokreslí návrh; zatím 7 přepočtené podle 40 → 15.
  tiny: { fontSize: 7, fontWeight: '700' },
} as const satisfies Record<IdentitySize, TextStyle>;
