import { badgeKinds, type BadgeKindName } from '@/ui/status/badge/badgeKinds';

/** Odznak stavu nabídky podle `state` ze serveru; stav, který aplikace nezná (novější server), odznak nemá. */
const badges: Readonly<Record<string, BadgeKindName>> = {
  draft: 'draft',
  sent: 'quoteSent',
  accepted: 'quoteAccepted',
  declined: 'quoteDeclined',
  expired: 'quoteExpired',
  /** Peníze zakázky (`money.quote.state`) posílají propadlou rovnou jako `lapsed`. */
  lapsed: 'quoteExpired',
  withdrawn: 'quoteWithdrawn',
};

/**
 * Odznak stavu nabídky. Odeslaná nabídka, které uplynula platnost, má na serveru stav `sent` a `lapsed` (uložený stav se
 * tím nemění), řekne se jako propadlá. Jediná definice pro řádek přihrádky, hlavičku detailu,
 * dlaždici „Nabídka“ v detailu zakázky, kartu zakázky i kapitolu člověka.
 */
export const quoteBadge = (state: string | null, lapsed: boolean): BadgeKindName | undefined => (state === 'sent' && lapsed ? 'quoteExpired' : state === null ? undefined : badges[state]);

/** Slovo stavu nabídky zakázky podle odznaku z dokladů; stav, který aplikace nezná (novější server), slovo nemá. */
export function quoteStateWord(state: string): string | undefined {
  const badge = quoteBadge(state, false);

  return badge === undefined ? undefined : badgeKinds[badge].label;
}
