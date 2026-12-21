/** Co systém telefonu odpověděl na žádost o oprávnění. */
export type AccessOutcome = 'granted' | 'denied';

/**
 * Druh přístupu, který telefon umí povolit z karty nabídky (#1635): modul ve složce podle druhu, ve vlastnosti `permission` modulu druhu v registru `accessKinds` (Účet),
 * s vlastní žádostí o oprávnění systému. Druh bez modulu (oznámení, přesměrování hovorů) karta „Povolit“ nenabídne.
 */
export type AccessKind = {
  /** Umí tohle sestavení aplikace o oprávnění požádat? Bez nativního modulu (starší vývojový build) ne a „Povolit“ se neukáže. */
  readonly available: () => boolean;
  /** Požádá systém o oprávnění; už dané nebo zamítnuté systém vyřídí bez dotazu. */
  readonly request: () => Promise<AccessOutcome>;
};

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
