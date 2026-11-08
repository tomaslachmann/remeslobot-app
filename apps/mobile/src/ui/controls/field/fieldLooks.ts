import type { TextStyle } from 'react-native';
import { colors, fieldSizes, typography, type FillColor, type TextColor } from '@/ui/theme';
import type { FrameLook } from '@/ui/controls/frame/frameStyle';

/** Rám pole (podklad má vždy) a barva nápovědy v jednom stavu. */
export type FieldLook = FrameLook & { readonly background: FillColor; readonly placeholder: TextColor };

/**
 * Registr stavů pole podle návrhu („Prázdné / aktivní / vyplněné / chyba“): prázdné s jemným
 * okrajem, aktivní s inkoustovým, vyplněné na měkké ploše bez okraje, chyba v barvě stavu
 * Nevratné. Nápověda je Šedá; na podkladu chyby by měla jen 4.3 : 1, proto je tam měkký
 * inkoust (8b, pravidlo 6). Pole se podle stavu nevětví, bere vzhled odsud.
 */
export const fieldLooks = {
  empty: {
    background: colors.fill.paper,
    outline: { line: colors.line.control, width: fieldSizes.borderWidth },
    placeholder: colors.text.gray,
  },
  focused: {
    background: colors.fill.paper,
    outline: { line: colors.line.strong, width: fieldSizes.focusedBorderWidth },
    placeholder: colors.text.gray,
  },
  filled: { background: colors.fill.surfaceSoft, outline: null, placeholder: colors.text.gray },
  error: {
    background: colors.status.irreversible.background,
    outline: { line: colors.line.irreversible, width: fieldSizes.focusedBorderWidth },
    placeholder: colors.text.inkSoft,
  },
} as const satisfies Record<string, FieldLook>;

export type FieldState = keyof typeof fieldLooks;

type FieldInput = { readonly focused: boolean; readonly value: string; readonly error: string | null | undefined };

/** Stav pole: chyba má přednost (zůstane vidět i při psaní), pak aktivní, vyplněné a prázdné. */
export function fieldState({ focused, value, error }: FieldInput): FieldState {
  if (error) return 'error';
  if (focused) return 'focused';

  return value === '' ? 'empty' : 'filled';
}

/**
 * Písmo v poli podle návrhu: nápověda prázdného pole obyčejným řezem, napsaná hodnota
 * polotučně. Velikost je stejná, takže se při psaní nic nepohne.
 */
export function fieldFont(value: string): TextStyle {
  const weight = value === '' ? typography.body.fontWeight : typography.control.fontWeight;

  return { fontSize: typography.control.fontSize, fontWeight: weight };
}

/**
 * Popisek a nápověda pole pro čtečku: pole nemá viditelný popisek (návrh), čtečka čte
 * `label` a chybu jako nápovědu hned u pole, nejen jako oznámení pod ním.
 */
export function fieldAccessibility(label: string, error: string | null | undefined) {
  return { accessibilityLabel: label, accessibilityHint: error || undefined };
}
