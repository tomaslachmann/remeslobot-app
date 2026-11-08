import { colors, outlineWidths, type FillColor, type TextColor } from '@/ui/theme';
import type { FrameLook } from '@/ui/controls/frame/frameStyle';

/** Vzhled volby (čip, segment): rám s podkladem vždy a barva textu. */
export type ChoiceLook = FrameLook & { readonly background: FillColor; readonly label: TextColor };

/**
 * Zapnutá a vypnutá volba podle návrhu („Výběr“): zapnutá je inkoust s bílým textem, vypnutá
 * papír s jemným okrajem. Čip i segment berou vzhled odsud, ať vypadají stejně.
 */
export const choiceLooks = {
  selected: { background: colors.fill.ink, label: colors.text.onInk, outline: null },
  unselected: { background: colors.fill.paper, label: colors.text.ink, outline: { line: colors.line.control, width: outlineWidths.idle } },
} as const satisfies Record<string, ChoiceLook>;

export function choiceLook(selected: boolean): ChoiceLook {
  return selected ? choiceLooks.selected : choiceLooks.unselected;
}

/**
 * Stav volby pro čtečku. Čip je zaškrtávátko a segment přepínač voleb (`radio`), u obou RN
 * převede `checked` na stav, který čte VoiceOver i TalkBack; `selected` navíc by VoiceOver
 * přečetl podruhé. Vypnutá volba stisk nepustí.
 */
export function choiceAccessibilityState(selected: boolean, disabled: boolean) {
  return { checked: selected, disabled };
}
