import { colors } from '../../theme';
import { choiceLooks, type ChoiceLook } from '../choice/choiceLooks';

/**
 * Zapnutá a vypnutá volba filtru nad podkladem místnosti (17a): zapnutá je inkoust s bílým
 * textem jako čip a segment, vypnutá papír na 90 % bez okraje.
 */
export const filterLooks = {
  selected: choiceLooks.selected,
  unselected: { background: colors.fill.paperOnGlow, label: colors.text.ink, outline: null },
} as const satisfies Record<string, ChoiceLook>;
