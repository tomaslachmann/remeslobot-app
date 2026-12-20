import type { AccessGrant, AccessKindModule } from './accessKind';
import { calendarKind } from './calendar/calendarKind';
import { contactsKind } from './contacts/contactsKind';

/**
 * Registr druhů přístupu v Účtu: nový druh je nový modul a řádek tady. Účet ukáže jen druhy, které dnes něco dělají.
 * TODO(#33): oznámení přibudou, až bude v mobilu push (`expo-notifications`); do té doby by vypínač nic neříkal.
 * TODO(#492): přesměrování hovorů přibude s průvodcem; server stav nikde nečte, vypínač by byl jen příznak.
 */
const modules: readonly AccessKindModule[] = [calendarKind, contactsKind];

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
