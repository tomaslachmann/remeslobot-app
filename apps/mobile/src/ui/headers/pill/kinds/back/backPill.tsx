import { Icon } from '../../../../icon/Icon';
import { colors, headerPillSizes } from '../../../../theme';
import type { HeaderPillKind } from '../../headerPillKind';

const { iconSize, ...padding } = headerPillSizes.back;

/**
 * Zpět (návrh „Vstup a hlavička“, „Hlavička stránky“): na Ploše s šipkou, nese název, kam se
 * vracíš („Zpět k Báře“). Stisk návrh nekreslí: ztmavne jako secondary (volba agenta k #426).
 */
export const backPill: HeaderPillKind = {
  mark: <Icon name="back" size={iconSize} tint={colors.text.ink} />,
  ...padding,
  background: colors.fill.surface,
  pressedBackground: colors.fill.surfacePressed,
};
