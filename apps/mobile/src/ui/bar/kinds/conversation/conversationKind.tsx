import { Icon } from '../../../icon/Icon';
import { barSizes, colors } from '../../../theme';

/** Ikona klávesnice na začátku pole: sem se píše. */
function KeyboardLeading() {
  return <Icon name="keyboardLine" size={barSizes.keyboardIconSize} tint={colors.text.ink} />;
}

/** Lišta v rozhovoru (návrh „Vstup a hlavička“, „Lišta · klid“). */
export const conversationKind = {
  placeholder: 'Zeptej se Báry…',
  Leading: KeyboardLeading,
  paddingStart: barSizes.keyboardPaddingStart,
} as const;
