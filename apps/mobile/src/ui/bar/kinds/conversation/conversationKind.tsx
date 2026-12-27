import { Icon } from '@/ui/icon/Icon';
import { barSizes, colors } from '@/ui/theme';
import { CHROME_MAX_FONT_SCALE } from '@/ui/accessibility/useLargeText';

/** Ikona klávesnice na začátku pole: sem se píše. */
function KeyboardLeading() {
  return <Icon name="keyboardLine" size={barSizes.keyboardIconSize} tint={colors.text.ink} />;
}

/** Lišta v rozhovoru (návrh „Vstup a hlavička“, „Lišta · klid“); nápověda podle návrhu 29j (zakladatel 27. 12. 2026 v PR #2528). */
export const conversationKind = {
  placeholder: () => 'Napiš, nebo vyfoť…',
  Leading: KeyboardLeading,
  paddingStart: barSizes.keyboardPaddingStart,
  placeholderMaxScale: CHROME_MAX_FONT_SCALE,
} as const;
