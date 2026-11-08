import type { TextStyle } from 'react-native';
import { typography } from '@/ui/theme';
import type { IdentitySize } from '@/ui/identity/identitySize';

/** Role písma iniciál podle velikosti avataru (návrh „Identita“: 48 → 17, 40 → 15). */
export const avatarInitials = {
  large: typography.initialsLarge,
  medium: typography.initialsMedium,
  small: typography.initialsSmall,
  tiny: typography.initialsTiny,
} as const satisfies Record<IdentitySize, TextStyle>;
