import type { TextStyle, ViewStyle } from 'react-native';
import { typography } from '@/ui/theme';

/** Písmo nadpisu a věty pod ním a rozvržení obsahu. */
export type ScreenHeading = { readonly title: TextStyle; readonly subtitle: TextStyle; readonly content: ViewStyle };

/**
 * Registr nadpisů obrazovky podle návrhu 14a: uvítání má velký nadpis a delší úvodní větu
 * svisle uprostřed volného místa, kroky (telefon, kód, souhlasy) nadpis 30 a větu 15 nahoře.
 * Obrazovka se podle druhu nevětví.
 */
export const screenHeadings = {
  display: { title: typography.display, subtitle: typography.lead, content: { flexGrow: 1, justifyContent: 'center' } },
  step: { title: typography.title, subtitle: typography.callout, content: {} },
} as const satisfies Record<string, ScreenHeading>;

export type ScreenHeadingName = keyof typeof screenHeadings;
