import { colors, type ColorPair } from '../../theme';

/** Popisek odznaku: konkrétní neprázdné slovo. Prázdný řetězec ani obecný `string` neprojde. */
export type BadgeLabel<Label extends string> = string extends Label ? never : Label extends '' ? never : Label;

/** Odznak: slovo a jeho podklad s textem. Stav má vždy slovo, nikdy jen barvu (8b, pravidlo 3). */
export type BadgeKind<Label extends string = string> = { readonly label: Label; readonly look: ColorPair };

/** Nový druh odznaku; bez slova ho typová kontrola nepustí. */
export function badgeKind<const Label extends string>(label: BadgeLabel<Label>, look: ColorPair): BadgeKind<Label> {
  return { label, look };
}

/**
 * Registr odznaků (návrh „Stavy a odznaky“). Barvy stavů z tokenů 8a: Zaplaceno je
 * Hotovo (zelená), Čeká na tebe a Po splatnosti jsou Pozor (jantarová, 8a „chybí údaj, po
 * splatnosti“; rozhodnutí zakladatele k #424). Koncept je neutrální Plocha, AI inkoust.
 * Červená (Nevratné) zůstává pro dobropis, smazání a chybu.
 * TODO(#423): ikony z návrhu (check-circle fill, clock bold, warning bold, sparkle fill, 13 b)
 * přidá komponenta ikon z #423.
 */
export const badgeKinds = {
  paid: badgeKind('Zaplaceno', colors.status.done),
  waitingForYou: badgeKind('Čeká na tebe', colors.status.attention),
  overdue: badgeKind('Po splatnosti', colors.status.attention),
  draft: badgeKind('Koncept', { background: colors.fill.surface, foreground: colors.text.ink }),
  ai: badgeKind('AI', { background: colors.fill.ink, foreground: colors.text.onInk }),
} as const;

export type BadgeKindName = keyof typeof badgeKinds;
