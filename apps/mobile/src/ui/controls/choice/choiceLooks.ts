import type { ViewStyle } from 'react-native';
import { colors, outlineWidths, type FillColor, type LineColor, type TextColor } from '../../theme';

/** Vzhled volby (čip, segment): podklad, text a okraj. */
export type ChoiceLook = { readonly background: FillColor; readonly label: TextColor; readonly outline: LineColor | null };

/**
 * Zapnutá a vypnutá volba podle návrhu („Výběr“): zapnutá je inkoust s bílým textem, vypnutá
 * papír s jemným okrajem. Čip i segment berou vzhled odsud, ať vypadají stejně.
 */
export const choiceLooks = {
  selected: { background: colors.fill.ink, label: colors.text.onInk, outline: null },
  unselected: { background: colors.fill.paper, label: colors.text.ink, outline: colors.line.control },
} as const satisfies Record<string, ChoiceLook>;

export function choiceLook(selected: boolean): ChoiceLook {
  return selected ? choiceLooks.selected : choiceLooks.unselected;
}

/** Podklad a okraj volby jako styl; zapnutá volba okraj nemá. */
export function choiceFrameStyle({ background, outline }: ChoiceLook): ViewStyle {
  return { backgroundColor: background, borderWidth: outline ? outlineWidths.idle : 0, borderColor: outline ?? undefined };
}

/**
 * Stav volby pro čtečku: zapnutá je zaškrtnutá i vybraná (TalkBack čte `checked`, VoiceOver
 * u přepínacích voleb `selected`), vypnutá volba stisk nepustí.
 */
export function choiceAccessibilityState(selected: boolean, disabled: boolean) {
  return { checked: selected, selected, disabled };
}
