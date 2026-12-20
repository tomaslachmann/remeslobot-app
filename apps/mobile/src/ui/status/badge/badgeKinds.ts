import type { IconName } from '@/ui/icon/icons';
import { colors, type ColorPair } from '@/ui/theme';

/** Popisek odznaku: konkrétní neprázdné slovo. Prázdný řetězec ani obecný `string` neprojde. */
export type BadgeLabel<Label extends string> = string extends Label ? never : Label extends '' ? never : Label;

/**
 * Odznak: slovo, ikona před ním (nebo žádná) a podklad s textem. Stav má vždy slovo, nikdy
 * jen barvu ani jen ikonu (8b, pravidlo 3).
 */
export type BadgeKind<Label extends string = string> = { readonly label: Label; readonly icon: IconName | null; readonly look: ColorPair };

/** Nový druh odznaku; bez slova ho typová kontrola nepustí. */
export function badgeKind<const Label extends string>(label: BadgeLabel<Label>, icon: IconName | null, look: ColorPair): BadgeKind<Label> {
  return { label, icon, look };
}

/**
 * Registr odznaků (návrh „Stavy a odznaky“). Barvy stavů z tokenů 8a: Zaplaceno je
 * Hotovo (zelená), Čeká na tebe a Po splatnosti jsou Pozor (jantarová, 8a „chybí údaj, po
 * splatnosti“; rozhodnutí zakladatele k #424). Koncept je neutrální Plocha, AI inkoust.
 * Červená (Nevratné) zůstává pro dobropis, smazání a chybu. Ikony podle návrhu (13 b):
 * check-circle, hodiny, výstražný trojúhelník a jiskra; Koncept ikonu nemá.
 *
 * Stavy odchozí zprávy v historii místnosti (#183, rozhodnutí manažera): Nedoručeno má barvu
 * chyby (Nevratné) a výstražný trojúhelník jako „Nedoručeno“ v 27a, Neodešlo barvu Pozor (Bára
 * se ptá „Poslat i tak?“). Čeká na odeslání je neutrální Plocha s hodinami. Nevím, jestli došla
 * (poskytovatel neodpověděl) má barvu Pozor jako Neodešlo: poctivě řekne, že to nevíme, a
 * „Poslat znovu?“ přijde v rozhovoru (rozhodnutí manažera k #183). Slovo a ikona Neodešlo a Čeká
 * na odeslání jsou volby agenta k #183, návrh je nekreslí.
 */
export const badgeKinds = {
  paid: badgeKind('Zaplaceno', 'checkCircle', colors.status.done),
  waitingForYou: badgeKind('Čeká na tebe', 'clock', colors.status.attention),
  overdue: badgeKind('Po splatnosti', 'warningTriangle', colors.status.attention),
  /** Faktura, která čeká na úhradu a ještě není po splatnosti (návrh 11d): neutrální Plocha jako Koncept. */
  waiting: badgeKind('Čeká', null, { background: colors.fill.surface, foreground: colors.text.ink }),
  draft: badgeKind('Koncept', null, { background: colors.fill.surface, foreground: colors.text.ink }),
  /** Stavy nabídky v Dokladech (#292, díl c): odeslaná je neutrální, přijatá Hotovo, odmítnutá a propadlá Pozor, stažená neutrální. Slova jsou volba agenta k #292. */
  quoteSent: badgeKind('Odeslána', null, { background: colors.fill.surface, foreground: colors.text.ink }),
  quoteAccepted: badgeKind('Přijata', 'checkCircle', colors.status.done),
  quoteDeclined: badgeKind('Odmítnuta', null, colors.status.attention),
  quoteExpired: badgeKind('Propadla', 'clock', colors.status.attention),
  quoteWithdrawn: badgeKind('Stažena', null, { background: colors.fill.surface, foreground: colors.text.inkSoft }),
  /** Rozdělaná zakázka v kapitole (návrh „Kapitola (zakázka)“): neutrální Plocha, popředí inkSoft (rozhodnutí manažera k #427). */
  inProgress: badgeKind('Rozdělaná', null, { background: colors.fill.surface, foreground: colors.text.inkSoft }),
  ai: badgeKind('AI', 'sparkle', { background: colors.fill.ink, foreground: colors.text.onInk }),
  undelivered: badgeKind('Nedoručeno', 'warningTriangle', colors.status.irreversible),
  notSent: badgeKind('Neodešlo', null, colors.status.attention),
  uncertain: badgeKind('Nevím, jestli došla', null, colors.status.attention),
  sending: badgeKind('Čeká na odeslání', 'clock', { background: colors.fill.surface, foreground: colors.text.inkSoft }),
  /**
   * Stav firmy v Účtu (#315, návrh 22a kreslí zelené „aktivní“): Bára běží naplno je Hotovo, šetří
   * (měkký strop útraty) a úsporný režim jsou Pozor; úsporný režim nese výstrahu. Slova jsou volba agenta k #315.
   */
  accountRunning: badgeKind('Běží naplno', 'checkCircle', colors.status.done),
  accountSaving: badgeKind('Šetří', null, colors.status.attention),
  accountReduced: badgeKind('Úsporný režim', 'warningTriangle', colors.status.attention),
} as const;

export type BadgeKindName = keyof typeof badgeKinds;
