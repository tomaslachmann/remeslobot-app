import { brandColors, outlineWidths } from '../../../ui/theme';
import type { FrameLook } from '../../../ui/controls/frame/frameStyle';

const { fill, line } = brandColors.google;

/**
 * Vzhled tlačítka Google ve světlém tématu (výplň #FFFFFF, okraj #747775). Stisk pravidla
 * neurčují; výplň zůstane bílá (logo má bílý podklad), zesílí jen okraj jako u našeho outline.
 * Vypnuté tlačítko zbledne celé, barvy značky se nemění.
 */
export const googleButtonLooks = {
  idle: { background: fill, outline: { line, width: outlineWidths.idle } },
  pressed: { background: fill, outline: { line, width: outlineWidths.pressed } },
} as const satisfies Record<string, FrameLook>;

/** Vzhled ve stavu; „pracuju“ má klidový vzhled jako naše tlačítko. */
export function googleButtonLook({ pressed, busy }: { readonly pressed: boolean; readonly busy: boolean }): FrameLook {
  return pressed && !busy ? googleButtonLooks.pressed : googleButtonLooks.idle;
}
