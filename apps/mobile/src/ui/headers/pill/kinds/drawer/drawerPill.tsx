import { Icon } from '../../../../icon/Icon';
import { colors, headerPillSizes } from '../../../../theme';
import type { HeaderPillKind } from '../../headerPillKind';

const { iconSize, ...padding } = headerPillSizes.drawer;

/**
 * Šuplík (návrh „Vstup a hlavička“): stojí nad aurou rozhovoru, proto má poloprůhledný Papír.
 * Stisk návrh nekreslí: přejde na plný Papír (volba agenta k #426).
 */
export const drawerPill: HeaderPillKind = {
  mark: <Icon name="archive" size={iconSize} tint={colors.text.ink} />,
  ...padding,
  background: colors.fill.paperOnAura,
  pressedBackground: colors.fill.paper,
};
