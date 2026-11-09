import type { IconName } from '@/ui/icon/icons';

/** Jak přihrádka vypadá na dlaždici celého šuplíku (10b): název pro řemeslníka a linková ikona. */
export type DrawerSectionLook = { readonly title: string; readonly icon: IconName };

/**
 * Přihrádky šuplíku podle stálého jména z kontraktu (CONTEXT: Přihrádka). Pořadí tu nic neznamená,
 * to určuje server. Stálý údaj na dlaždici („24 lidí“, „dluží 2 375“) zatím není (rozhodnutí
 * zakladatele 9. 11. 2026), doplní ho ticket obsahu každé přihrádky.
 *
 * TODO(#879): registr přihrádek rozšířit o text prázdného stavu a přepínač, každou přihrádku jako
 * modul ve vlastní podsložce.
 */
const looks = {
  // TODO(#288): údaj na dlaždici Lidé.
  people: { title: 'Lidé', icon: 'usersLine' },
  // TODO(#289): údaj na dlaždici Zakázky.
  jobs: { title: 'Zakázky', icon: 'hammerLine' },
  // TODO(#292): údaj na dlaždici Doklady.
  documents: { title: 'Doklady', icon: 'receiptLine' },
  // TODO(#293): údaj na dlaždici Peníze a tečka u dluhu.
  money: { title: 'Peníze', icon: 'coinsLine' },
  // TODO(#290): údaj na dlaždici Dny.
  days: { title: 'Dny', icon: 'calendarCheckLine' },
  // TODO(#70): údaj na dlaždici Zápisník.
  notebook: { title: 'Zápisník', icon: 'notepadLine' },
  // TODO(#294): údaj na dlaždici Ceník.
  price_list: { title: 'Ceník', icon: 'tagLine' },
  // TODO(#295): údaj na dlaždici Dohody.
  agreements: { title: 'Dohody', icon: 'handshakeLine' },
  // TODO(#291): údaj na dlaždici Co udělala Bára. TODO(#457): jméno parťáka z API.
  step_log: { title: 'Co udělala Bára', icon: 'notebookLine' },
} as const satisfies Record<string, DrawerSectionLook>;

const byName: ReadonlyMap<string, DrawerSectionLook> = new Map(Object.entries(looks));

/** Vzhled přihrádky `name`; `null` u jména, které aplikace nezná (novější server). */
export const drawerSectionLook = (name: string): DrawerSectionLook | null => byName.get(name) ?? null;
