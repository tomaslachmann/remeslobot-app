import type { AccessKind } from './AccessKind';
import { calendarAccess } from './kinds/calendar/calendarAccess';
import { contactsAccess } from './kinds/contacts/contactsAccess';

/**
 * Registr druhů přístupu, které telefon povolí z karty, podle jména druhu ze serveru. Nový druh = nový modul ve složce
 * `kinds` a záznam tady; karta se podle druhu nevětví.
 */
export const accessKinds: Readonly<Record<string, AccessKind>> = {
  calendar: calendarAccess,
  contacts: contactsAccess,
};

/** Modul druhu `name`; `undefined` u druhu, který telefon z karty nepovolí (nebo ho nezná novější server). */
export const accessKindOf = (name: string): AccessKind | undefined => (Object.hasOwn(accessKinds, name) ? accessKinds[name] : undefined);
