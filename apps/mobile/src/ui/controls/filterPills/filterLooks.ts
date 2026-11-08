import { colors } from '@/ui/theme';
import { choiceLooks, type ChoiceLook } from '@/ui/controls/choice/choiceLooks';

/**
 * Zapnutá a vypnutá volba filtru nad podkladem místnosti (17a): zapnutá je inkoust s bílým
 * textem jako čip a segment, vypnutá papír na 90 % s jemným okrajem jako vypnutý čip.
 */
export const filterLooks = {
  selected: choiceLooks.selected,
  unselected: { ...choiceLooks.unselected, background: colors.fill.paperOnGlow },
} as const satisfies Record<string, ChoiceLook>;
