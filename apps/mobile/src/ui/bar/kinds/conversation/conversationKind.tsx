import type { Assistant } from '@/ui/identity/assistant/assistantIdentity';
import { Icon } from '@/ui/icon/Icon';
import { barSizes, colors } from '@/ui/theme';
import { CHROME_MAX_FONT_SCALE } from '@/ui/accessibility/useLargeText';

/** Ikona klávesnice na začátku pole: sem se píše. */
function KeyboardLeading() {
  return <Icon name="keyboardLine" size={barSizes.keyboardIconSize} tint={colors.text.ink} />;
}

/** Lišta v rozhovoru (návrh „Vstup a hlavička“, „Lišta · klid“). */
export const conversationKind = {
  placeholder: ({ forms }: Assistant) => `Zeptej se ${forms.genitive}…`,
  Leading: KeyboardLeading,
  paddingStart: barSizes.keyboardPaddingStart,
  placeholderMaxScale: CHROME_MAX_FONT_SCALE,
} as const;
