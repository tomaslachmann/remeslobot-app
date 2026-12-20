import type { AccessGrant } from './kinds/accessKind';

const grant = (kind: string, state: AccessGrant['state'], scope: AccessGrant['scope'] = 'member', snoozed_until: string | null = null): AccessGrant => ({ kind, state, snoozed_until, scope });

/** Oznámení zapnutá, kalendář i kontakty zapnuté, přesměrování hovorů (firma) vypnuté: řemeslník, který dal přístupy telefonu. */
export const allGiven: AccessGrant[] = [grant('notifications', 'granted'), grant('calendar', 'granted'), grant('contacts', 'granted'), grant('call_forwarding', 'none', 'company')];

/** Nový člověk: nic nenabídnuto, kalendář odmítnutý „Teď ne“. */
export const nothingGiven: AccessGrant[] = [grant('notifications', 'none'), grant('calendar', 'declined', 'member', '2026-12-31T09:00:00+01:00'), grant('contacts', 'revoked', 'member', '2026-12-31T09:00:00+01:00'), grant('call_forwarding', 'none', 'company')];

/** Přesměrování hovorů zapnuté pro firmu. */
export const forwardingOn: AccessGrant[] = [grant('notifications', 'granted'), grant('call_forwarding', 'granted', 'company')];

/** Novější server s druhem, který aplikace nezná. */
export const withUnknownKind: AccessGrant[] = [grant('mailbox', 'granted'), ...allGiven];
