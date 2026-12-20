import type { AccessGrant, AccessKindModule } from './accessKind';
import { calendarKind } from './calendar/calendarKind';
import { callForwardingKind } from './callForwarding/callForwardingKind';
import { contactsKind } from './contacts/contactsKind';
import { notificationsKind } from './notifications/notificationsKind';

/** Registr druhů přístupu v Účtu: nový druh je nový modul a řádek tady. */
const modules: readonly AccessKindModule[] = [notificationsKind, calendarKind, contactsKind, callForwardingKind];

/** Modul druhu `name`; druh, který aplikace nezná (novější server), nemá nic. */
export const accessKindOf = (name: string): AccessKindModule | undefined => modules.find((module) => module.name === name);

/** Řádek oddílu: přístup ze serveru a modul jeho druhu. */
export type AccessRow = {
  readonly grant: AccessGrant;
  readonly module: AccessKindModule;
  /** Přístup je udělený, vypínač je zapnutý. */
  readonly on: boolean;
};

/**
 * Řádky v pořadí, které pro Účet určil server. Druh, který aplikace nezná (novější server), řádek nemá.
 * Zapnutý je jen udělený přístup; nenabídnutý, odmítnutý i odebraný je vypnutý.
 */
export const accessRows = (grants: readonly AccessGrant[]): AccessRow[] =>
  grants.flatMap((grant) => {
    const module = accessKindOf(grant.kind);

    return module === undefined ? [] : [{ grant, module, on: grant.state === 'granted' }];
  });
