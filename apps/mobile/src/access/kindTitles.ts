/**
 * Český název každého druhu přístupu na serveru (`AccessKinds`), jedna definice pro Účet (`title` modulu druhu) i pro deník
 * Báry, který pojmenuje i vypnutý druh, který Účet neukazuje (oznámení, přesměrování hovorů). Nový druh na serveru = nový řádek tady.
 */
export const accessKindTitles = {
  calendar: 'Kalendář',
  contacts: 'Kontakty',
  notifications: 'Oznámení',
  call_forwarding: 'Přesměrování hovorů',
} as const satisfies Readonly<Record<string, string>>;

/** Název druhu `name`; druh, který aplikace nezná (novější server), nemá nic. */
export const accessKindTitle = (name: string): string | undefined => (Object.hasOwn(accessKindTitles, name) ? accessKindTitles[name as keyof typeof accessKindTitles] : undefined);
