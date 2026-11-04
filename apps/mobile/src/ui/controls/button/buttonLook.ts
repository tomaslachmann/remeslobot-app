import type { ViewStyle } from 'react-native';
import type { ButtonLook, ButtonLooks } from './buttonVariants';

type ButtonState = { readonly disabled: boolean; readonly busy: boolean; readonly pressed: boolean };

/**
 * Vzhled tlačítka ve stavu. „Pracuju“ (`busy`) má klidový vzhled a jen blokuje stisk: zbledlé
 * tlačítko by na slunci vypadalo, že se nic neděje, a indikátor na něm by nebyl vidět.
 * Vzhled vypnutého je jen pro `disabled`.
 */
export function buttonLook(looks: ButtonLooks, { disabled, busy, pressed }: ButtonState): ButtonLook {
  if (disabled) {
    return looks.disabled;
  }

  return pressed && !busy ? looks.pressed : looks.idle;
}

/** Podklad a okraj vzhledu jako styl; odkaz bez podkladu a okraje zůstane průhledný. */
export function buttonFrameStyle({ background, outline }: ButtonLook): ViewStyle {
  return { backgroundColor: background ?? undefined, borderWidth: outline?.width ?? 0, borderColor: outline?.line };
}

/**
 * Stav pro čtečku a pro stisk. Tlačítko „pracuju“ stisk nepustí, proto ho čtečka hlásí
 * i jako nedostupné, nejen zaneprázdněné (VoiceOver jinak čte jen „busy“).
 */
export function buttonAccessibilityState({ disabled, busy }: Omit<ButtonState, 'pressed'>): { disabled: boolean; busy: boolean } {
  return { disabled: disabled || busy, busy };
}
