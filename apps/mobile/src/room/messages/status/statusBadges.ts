import { roomTexts } from '@/room/roomTexts';
import type { BadgeKindName } from '@/ui/status/badge/badgeKinds';
import type { RoomMessage } from '@/room/history/roomSource';

/** Odznak pod bublinou: druh a slova místo slova druhu. */
export type StatusBadge = { readonly kind: BadgeKindName; readonly text?: string };

type OutboundStatus = NonNullable<RoomMessage['status']>;

/**
 * Odznak stavu odchozí zprávy v historii (#183, rozhodnutí manažera): historie je pravdivý
 * záznam, takže co k zákazníkovi nedošlo nebo ještě neodešlo, nevypadá jako odeslané.
 * Nedoručená (`failed`) „Nedoručeno“, stažená dispečerem (`withdrawn`) „Neodešlo“, nejistá
 * (`unknown`, poskytovatel neodpověděl) „Nevím, jestli došla“, čekající a předávaná
 * „Čeká na odeslání“. Odeslaná, doručená a přečtená odznak nemají; vrácenou (`undone`) API
 * v historii nepošle. Nový stav v kontraktu = nový záznam (typ to vynutí).
 */
const statusBadges: { readonly [Status in OutboundStatus]: BadgeKindName | null } = {
  queued: 'sending',
  dispatching: 'sending',
  sent: null,
  unknown: 'uncertain',
  delivered: null,
  read: null,
  failed: 'undelivered',
  withdrawn: 'notSent',
  undone: null,
};

/** Odznak zprávy podle stavu z API; příchozí zpráva stav nemá. Zpráva, která čeká na dobu zpráv, řekne, kdy odejde (#2550). */
export function badgeOf({ status, leaves }: Pick<RoomMessage, 'status' | 'leaves'>): StatusBadge | undefined {
  const kind = status === null ? null : statusBadges[status];

  return kind === null ? undefined : { kind, ...(leaves === undefined ? {} : { text: roomTexts.leaves(leaves.spoken) }) };
}
