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
