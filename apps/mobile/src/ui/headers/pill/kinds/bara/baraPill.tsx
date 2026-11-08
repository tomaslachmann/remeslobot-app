import { Orb } from '@/ui/identity/orb/Orb';
import { colors, headerPillSizes } from '@/ui/theme';
import type { HeaderPillKind } from '@/ui/headers/pill/headerPillKind';

/**
 * Bára v hlavičce místnosti (17a): koule 32 a její jméno na papíru 90 % nad podkladem v barvě
 * člověka. Ťuknutí vrátí do rozhovoru s Bárou. Stisk návrh nekreslí: přejde na plný Papír
 * jako Šuplík (volba agenta k #183).
 */
export const baraPill: HeaderPillKind = {
  mark: <Orb size="pill" />,
  ...headerPillSizes.bara,
  background: colors.fill.paperOnGlow,
  pressedBackground: colors.fill.paper,
};
