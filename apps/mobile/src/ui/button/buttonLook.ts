import type { ButtonLook, ButtonVariant } from './buttonVariants';

type ButtonState = { readonly disabled: boolean; readonly busy: boolean; readonly pressed: boolean };

/**
 * Vzhled tlačítka ve stavu. „Pracuju“ (`busy`) má klidový vzhled a jen blokuje stisk: zbledlé
 * tlačítko by na slunci vypadalo, že se nic neděje, a indikátor na něm by nebyl vidět.
 * Vzhled vypnutého je jen pro `disabled`.
 */
export function buttonLook(variant: ButtonVariant, { disabled, busy, pressed }: ButtonState): ButtonLook {
  if (disabled) {
    return variant.disabled;
  }

  return pressed && !busy ? variant.pressed : variant.idle;
}
