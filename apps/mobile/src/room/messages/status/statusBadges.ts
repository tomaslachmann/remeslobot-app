import type { BadgeKindName } from '../../../ui/status/badge/badgeKinds';
import type { RoomMessage } from '../../history/roomSource';

type OutboundStatus = NonNullable<RoomMessage['status']>;

/**
 * Odznak stavu odchozí zprávy v historii (#183, rozhodnutí manažera): historie je pravdivý
 * záznam, takže co k zákazníkovi nedošlo nebo ještě neodešlo, nevypadá jako odeslané.
 * Nedoručená (`failed`) „Nedoručeno“, stažená dispečerem (`withdrawn`) „Neodešlo“, čekající
 * a předávaná „Čeká na odeslání“. Odeslaná, doručená a přečtená odznak nemají; vrácenou
 * (`undone`) API v historii nepošle. Nový stav v kontraktu = nový záznam (typ to vynutí).
 * TODO(#184): „Vrátit“ u čekající zprávy patří ke skladateli.
 */
const statusBadges: { readonly [Status in OutboundStatus]: BadgeKindName | null } = {
  queued: 'sending',
  dispatching: 'sending',
  sent: null,
  // Nejistá (poskytovatel neodpověděl): zatím bez odznaku, otevřená otázka k #183.
  unknown: null,
  delivered: null,
  read: null,
  failed: 'undelivered',
  withdrawn: 'notSent',
  undone: null,
};

/** Odznak zprávy podle stavu z API; příchozí zpráva stav nemá. */
export function badgeOf(status: RoomMessage['status']): BadgeKindName | undefined {
  return status === null ? undefined : (statusBadges[status] ?? undefined);
}
